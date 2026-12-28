<?php

namespace App\Services;

use App\Exceptions\UserFacingException;
use App\Models\Customer;
use App\Models\LineUser;
use App\Models\MailLog;
use App\Models\Reservation;
use App\Models\ReservationNotice;
use App\Models\Service;
use App\Services\Line\ReservationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReservationBooker
{
    public function __construct(
        private AvailabilityService $availability,
        private ReservationNotifier $notifier,
    ) {
    }

    /**
     * 予約を確定する。1件ずつ順番に処理し、その中で空きを再確認して、
     * 同時アクセスによるダブルブッキングを防ぐ。
     *
     * @param array{name: string, kana?: string, phone: string, email?: string, request_note?: string} $input
     * @param LineUser|null $lineUser LINEから予約した人（本人確認ずみ）。受付のお知らせをLINEで送る
     *
     * @throws UserFacingException 予約できないとき
     */
    public function book(Service $service, CarbonImmutable $startsAt, array $input, ?LineUser $lineUser = null): Reservation
    {
        $reservation = ReservationLock::run(fn () => $this->create($service, $startsAt, $input, $lineUser));

        $lineUser?->recordAction('booking', "［LINEから予約］{$reservation->dateTimeLabel()} {$service->name}（{$reservation->code}）");

        // お知らせは予約が確定したあとに送る（送れなくても予約は成立させる）
        $this->notifier->notify($reservation, ReservationNotice::RECEIVED);

        return $reservation;
    }

    private function create(Service $service, CarbonImmutable $startsAt, array $input, ?LineUser $lineUser): Reservation
    {
        return DB::transaction(function () use ($service, $startsAt, $input, $lineUser) {
            if (! $this->availability->isBookable($service, $startsAt)) {
                throw new UserFacingException('選択された枠は予約できません（他のお客様の予約と重なった可能性があります）');
            }

            $lineUser?->ensureCanAddReservation();

            $customer = $this->findOrCreateCustomer($input);

            $reservation = Reservation::create([
                'code' => Reservation::generateCode(),
                'customer_id' => $customer->id,
                'service_id' => $service->id,
                'date' => $startsAt->toDateString(),
                'starts_at' => $startsAt->format('H:i'),
                'ends_at' => $startsAt->addMinutes($service->duration_minutes)->format('H:i'),
                'status' => 'pending',
                'request_note' => $input['request_note'] ?? '',
                'line_user_id' => $lineUser?->id,
            ]);

            $lineUser?->rememberBooking($customer, $input);

            $this->logConfirmationMail($reservation);

            return $reservation;
        });
    }

    /** 電話番号（正規化済み）で既存顧客に名寄せし、なければ新規作成する。 */
    private function findOrCreateCustomer(array $input): Customer
    {
        $phone = Customer::normalizePhone($input['phone']);
        $customer = Customer::where('phone', $phone)->first();

        if ($customer) {
            // 最新の連絡先情報で上書き（メモは保持）
            $customer->update([
                'name' => $input['name'],
                'kana' => $input['kana'] ?? $customer->kana,
                'email' => $input['email'] ?? $customer->email,
            ]);

            return $customer;
        }

        return Customer::create([
            'name' => $input['name'],
            'kana' => $input['kana'] ?? '',
            'phone' => $phone,
            'email' => $input['email'] ?? '',
        ]);
    }

    /**
     * 予約確認メールの記録。
     * デモでは実送信せず mail_logs に保存し、管理画面から内容を確認できるようにしている。
     * 実案件では Mailable + キュー送信に置き換える箇所。
     */
    private function logConfirmationMail(Reservation $reservation): void
    {
        $reservation->load(['customer', 'service']);
        $to = $reservation->customer->email ?: '（メールアドレス未登録）';

        MailLog::create([
            'reservation_id' => $reservation->id,
            'to' => $to,
            'subject' => "【BARBER KAKU】ご予約を受け付けました（{$reservation->code}）",
            'body' => implode("\n", [
                "{$reservation->customer->name} 様",
                '',
                'ご予約ありがとうございます。以下の内容で受け付けました。',
                '',
                "予約番号: {$reservation->code}",
                "メニュー: {$reservation->service->name}",
                "日時: {$reservation->date->isoFormat('YYYY年M月D日(ddd)')} {$reservation->starts_at}〜{$reservation->ends_at}",
                "料金: ¥" . number_format($reservation->service->price) . "（税込）",
                '',
                $reservation->line_user_id
                    ? '前日までのキャンセルは、公式LINEのメニュー「予約の確認・キャンセル」から承ります。'
                    : '変更・キャンセルはお電話にてご連絡ください。',
                'BARBER KAKU（架空の店舗です）',
            ]),
        ]);
    }
}
