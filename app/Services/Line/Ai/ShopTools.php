<?php

namespace App\Services\Line\Ai;

use App\Models\Customer;
use App\Models\LineUser;
use App\Models\Reservation;
use App\Models\Service;
use App\Services\AvailabilityService;
use App\Services\Line\Liff;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * AI に渡す「道具」（tool use）の定義と実行。
 * どれも読み取り専用で、予約の確定・変更はさせない（誤予約を防ぐため予約画面へ案内する）。
 * 例外は handoff_to_staff（有人対応モードへの切り替え）だけ。
 */
class ShopTools
{
    public const HANDOFF = 'handoff_to_staff';

    /** 店舗のよくある質問（架空の店舗の設定） */
    public const FAQ = [
        '支払い方法' => '現金・クレジットカード・QRコード決済（PayPay等）がご利用いただけます。',
        '駐車場' => '専用駐車場はありません。近隣のコインパーキングをご利用ください。',
        '遅刻' => '15分以上遅れる場合はお電話ください。後のご予約状況によりメニューを短くさせていただく場合があります。',
        'お子様' => '小学生以上のお子様のカットを承っています（メニューは大人と同じです）。',
        '席数' => '1席・スタッフ1名の完全予約制です。',
        '住所・アクセス' => 'BARBER KAKU は自主制作デモの架空の店舗のため、実際の住所はありません。',
    ];

    public function __construct(private AvailabilityService $availability)
    {
    }

    /** Claude API の tools に渡す定義（SDK の camelCase キー） */
    public function definitions(): array
    {
        return [
            [
                'name' => 'search_availability',
                'description' => '予約の空き枠を調べる。「明日の午後空いてる？」「土曜は？」など空き状況の質問には、推測せず必ずこの道具で調べてから答えること。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string', 'description' => '調べ始める日（YYYY-MM-DD）'],
                        'days' => ['type' => 'integer', 'description' => '何日分調べるか（1〜7、既定1）'],
                        'period' => [
                            'type' => 'string',
                            'enum' => ['any', 'morning', 'afternoon', 'evening'],
                            'description' => '時間帯。morning=10-12時、afternoon=12-17時、evening=17-19時、any=終日',
                        ],
                        'service_id' => ['type' => 'integer', 'description' => 'メニューのID（get_menu で分かる）。省略時はカット'],
                    ],
                    'required' => ['date'],
                ],
            ],
            [
                'name' => 'get_menu',
                'description' => 'メニュー（施術内容・所要時間・税込料金）と予約画面のURLを取得する。',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'get_shop_faq',
                'description' => '営業時間・定休日・支払い方法・駐車場・キャンセル方法など、店舗のよくある質問と答えを取得する。',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_my_reservations',
                'description' => 'いま話しているお客様がLINEから取った、これからの予約を調べる。「私の予約は？」「予約をキャンセルしたい」などでは、まずこの道具を使う。予約番号は要らない。',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name' => 'lookup_reservation',
                'description' => 'Webで取った予約を確認する（list_my_reservations で見つからないときに使う）。本人確認のため、予約番号（Rから始まる8文字）と予約時の電話番号の下4桁の両方が必要。どちらかが分からない場合は道具を使わず、お客様に尋ねること。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'reservation_code' => ['type' => 'string', 'description' => '予約番号（例: RAB12CD3）'],
                        'phone_last4' => ['type' => 'string', 'description' => '電話番号の下4桁'],
                    ],
                    'required' => ['reservation_code', 'phone_last4'],
                ],
            ],
            [
                'name' => self::HANDOFF,
                'description' => 'スタッフ（人）に対応を引き継ぐ。お客様が人との会話を望んだとき、クレーム・苦情、道具で調べても答えられない質問、体調や肌トラブルなど個別の判断が要る相談のときに使う。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'reason' => [
                            'type' => 'string',
                            'enum' => ['request_human', 'complaint', 'unanswerable', 'other'],
                        ],
                        'summary' => ['type' => 'string', 'description' => 'スタッフ向けの用件の要約（1〜2文）'],
                    ],
                    'required' => ['reason', 'summary'],
                ],
            ],
        ];
    }

    /** 道具を実行し、AI に返す結果（JSON にできる配列）を返す */
    public function run(string $name, array $input, LineUser $user): array
    {
        try {
            return match ($name) {
                'search_availability' => $this->searchAvailability($input),
                'get_menu' => $this->menu(),
                'get_shop_faq' => $this->faq(),
                'list_my_reservations' => $this->myReservations($user),
                'lookup_reservation' => $this->lookupReservation($input, $user),
                self::HANDOFF => $this->handoff($input, $user),
                default => ['error' => "不明な道具です: {$name}"],
            };
        } catch (Throwable $e) {
            report($e);

            return ['error' => '調べている途中でエラーが起きました。'];
        }
    }

    public function searchAvailability(array $input): array
    {
        $service = isset($input['service_id'])
            ? Service::active()->find((int) $input['service_id'])
            : null;
        $service ??= Service::active()->first();
        if (! $service) {
            return ['error' => 'メニューが登録されていません'];
        }

        try {
            $from = CarbonImmutable::parse((string) ($input['date'] ?? ''))->startOfDay();
        } catch (Throwable) {
            return ['error' => '日付の形式が正しくありません（YYYY-MM-DD）'];
        }

        $today = CarbonImmutable::today();
        $lastDay = $today->addDays(AvailabilityService::BOOKABLE_DAYS);
        if ($from < $today) {
            return ['error' => '過去の日付は予約できません', 'today' => $today->toDateString()];
        }
        if ($from > $lastDay) {
            return ['error' => '予約できるのは' . AvailabilityService::BOOKABLE_DAYS . '日先（' . $lastDay->toDateString() . '）までです'];
        }

        [$fromHour, $toHour] = match ($input['period'] ?? 'any') {
            'morning' => [10, 12],
            'afternoon' => [12, 17],
            'evening' => [17, 19],
            default => [0, 24],
        };

        $days = min(7, max(1, (int) ($input['days'] ?? 1)));
        $result = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->addDays($i);
            if ($date > $lastDay) {
                break;
            }
            $label = $date->isoFormat('M月D日(ddd)');
            if ($this->availability->isClosed($date)) {
                $result[] = ['date' => $date->toDateString(), 'label' => $label, 'closed' => true, 'note' => '定休日'];
                continue;
            }
            $times = collect($this->availability->slotsForDate($service, $date))
                ->filter(fn ($s) => $s['available'])
                ->pluck('time')
                ->filter(fn ($t) => (int) substr($t, 0, 2) >= $fromHour && (int) substr($t, 0, 2) < $toHour)
                ->values()
                ->all();
            $result[] = ['date' => $date->toDateString(), 'label' => $label, 'closed' => false, 'available_start_times' => $times];
        }

        return [
            'service' => ['id' => $service->id, 'name' => $service->name, 'duration_minutes' => $service->duration_minutes],
            'days' => $result,
            'booking_url' => $this->bookingUrl(),
            'note' => '表示は開始時刻。予約の確定は予約画面から行う（ここでは予約できない）',
        ];
    }

    public function menu(): array
    {
        return [
            'menu' => Service::active()->get()->map(fn (Service $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'duration_minutes' => $s->duration_minutes,
                'price_yen_tax_included' => $s->price,
                'description' => $s->description,
            ])->all(),
            'booking_url' => $this->bookingUrl(),
        ];
    }

    public function faq(): array
    {
        $weekdays = ['日', '月', '火', '水', '木', '金', '土'];

        return [
            '営業時間' => sprintf('%d:00〜%d:00（最終受付はメニューの所要時間により異なります）',
                AvailabilityService::OPEN_HOUR, AvailabilityService::CLOSE_HOUR),
            '定休日' => $weekdays[AvailabilityService::CLOSED_WEEKDAY] . '曜日',
            '予約の変更・キャンセル' => $this->cancelGuide(),
            '予約' => '完全予約制。予約画面から' . AvailabilityService::BOOKABLE_DAYS . '日先まで予約できます: ' . $this->bookingUrl(),
        ] + self::FAQ;
    }

    public function lookupReservation(array $input, LineUser $user): array
    {
        $code = trim((string) ($input['reservation_code'] ?? ''));
        $last4 = Customer::normalizePhone((string) ($input['phone_last4'] ?? ''));

        if ($code === '' || strlen($last4) !== 4) {
            return ['error' => '予約番号と電話番号の下4桁の両方が必要です'];
        }

        $reservation = Reservation::findByCodeAndPhone($code, $last4);
        if (! $reservation) {
            // どちらが違うかは教えない（総当たりで予約番号を探られないように）
            return ['found' => false, 'message' => '予約番号と電話番号の組み合わせに一致する予約が見つかりません'];
        }

        return [
            'found' => true,
            'reservation' => $this->describe($reservation, $user),
            'cancel_guide' => $this->cancelGuide(needsRegistration: $reservation->line_user_id !== $user->id),
        ];
    }

    /** いま話している人がLINEから取った、これからの予約 */
    public function myReservations(LineUser $user): array
    {
        $reservations = $user->reservations()->upcoming()->with('service')->limit(5)->get();

        return [
            'reservations' => $reservations->map(fn (Reservation $r) => $this->describe($r, $user))->all(),
            'cancel_guide' => $this->cancelGuide(),
        ] + ($reservations->isEmpty()
            ? ['note' => 'LINEから取った、これからの予約はない。Webで取った予約は、予約番号と電話番号の下4桁を聞いて lookup_reservation で調べる']
            : []);
    }

    private function describe(Reservation $reservation, LineUser $user): array
    {
        return [
            'code' => $reservation->code,
            'menu' => $reservation->service->name,
            'date' => $reservation->date->isoFormat('YYYY年M月D日(ddd)'),
            'time' => "{$reservation->starts_at}〜{$reservation->ends_at}",
            'price_yen_tax_included' => $reservation->service->price,
            'status' => $reservation->statusLabel(),
            'cancellable_online' => Liff::enabled() && $reservation->line_user_id === $user->id && $reservation->isCancellableOnline(),
        ];
    }

    /** 予約の変更・キャンセルの案内（AI はキャンセルを実行できないので、画面か電話へ案内する） */
    private function cancelGuide(bool $needsRegistration = false): string
    {
        return Liff::enabled()
            ? 'キャンセルは前日まで、次の画面でお客様ご自身に行っていただく: ' . Liff::url('reservations')
                . ($needsRegistration ? ' この予約はWebで取ったものなので、先にその画面の「Webで取った予約をLINEに登録する」で、予約番号と電話番号の下4桁を入れて登録する。' : '')
                . ' 日時の変更は、キャンセルしてから予約を取り直す。当日のキャンセルはお電話で承る（デモのため実際の電話番号はない）。'
            : '前日までにお電話でご連絡ください（デモのため実際の電話番号はありません）。当日のキャンセルもお電話で承ります。';
    }

    private function handoff(array $input, LineUser $user): array
    {
        $reasons = [
            'request_human' => 'お客様が人との会話を希望',
            'complaint' => 'クレーム・苦情',
            'unanswerable' => 'AIでは答えられない質問',
            'other' => 'その他',
        ];
        $reason = $reasons[$input['reason'] ?? 'other'] ?? 'その他';
        $summary = trim((string) ($input['summary'] ?? ''));

        $user->switchToHuman(mb_substr($reason . ($summary !== '' ? "：{$summary}" : ''), 0, 250));

        return ['ok' => true];
    }

    public function bookingUrl(): string
    {
        return Liff::enabled() ? Liff::url('booking') : (string) config('line.booking_url');
    }
}
