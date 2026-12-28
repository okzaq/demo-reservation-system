<?php

namespace App\Services\Line\Ai;

use App\Models\LineUser;
use Carbon\CarbonImmutable;

/**
 * ANTHROPIC_API_KEY 未設定のときの応答（キーワードで道具を選ぶ簡易版）。
 * Claude 版と同じ ShopTools を呼ぶので、空き枠などは実データで答える。
 * ローカル開発・テスト・キー未設定の環境で、一連の流れを費用なしで確かめるためのもの。
 */
class MockShopAssistant implements ShopAssistant
{
    private const FOOTER = "\n\n（AIモック応答：APIキー未設定のため簡易応答です）";

    public function __construct(private ShopTools $tools)
    {
    }

    public function respond(LineUser $user, array $history): AssistantReply
    {
        $text = (string) (collect($history)->where('role', 'user')->last()['content'] ?? '');
        $t = mb_convert_kana($text, 'as'); // 全角英数を半角に

        if (preg_match('/(人と|スタッフ|担当|店長|クレーム|苦情|ひどい|最悪)/u', $t)) {
            $complaint = (bool) preg_match('/(クレーム|苦情|ひどい|最悪)/u', $t);
            $this->tools->run(ShopTools::HANDOFF, [
                'reason' => $complaint ? 'complaint' : 'request_human',
                'summary' => mb_substr($text, 0, 80),
            ], $user);

            return new AssistantReply('', handoff: true, toolsUsed: [ShopTools::HANDOFF], engine: 'mock');
        }

        if (preg_match('/\b(R[A-Z0-9]{7})\b/i', $t, $code)) {
            if (! preg_match('/(?<!\d)(\d{4})(?!\d)/', str_replace($code[1], '', $t), $last4)) {
                return $this->reply('予約番号を確認しました。ご本人確認のため、予約時の電話番号の下4桁も送ってください。', []);
            }
            $r = $this->tools->run('lookup_reservation', ['reservation_code' => $code[1], 'phone_last4' => $last4[1]], $user);
            $body = ($r['found'] ?? false)
                ? "ご予約を確認しました。\n{$r['reservation']['date']} {$r['reservation']['time']}\n{$r['reservation']['menu']}（{$r['reservation']['status']}）\n{$r['cancel_guide']}"
                : '予約番号と電話番号の組み合わせに一致する予約が見つかりませんでした。もう一度ご確認ください。';

            return $this->reply($body, ['lookup_reservation']);
        }

        if (preg_match('/(私の予約|予約.*(確認|キャンセル|変更|いつ))/u', $t)) {
            $r = $this->tools->run('list_my_reservations', [], $user);
            $lines = collect($r['reservations'] ?? [])->map(fn ($v) => "・{$v['date']} {$v['time']} {$v['menu']}（{$v['status']}）")->implode("\n");

            return $this->reply($lines === ''
                ? 'LINEから取った、これからのご予約はありません。Webで取ったご予約は、予約番号と電話番号の下4桁を送ってください。'
                : "これからのご予約です。\n{$lines}\n{$r['cancel_guide']}", ['list_my_reservations']);
        }

        if (preg_match('/(空い|空き|あいて|あいてる|予約でき|取れ)/u', $t)) {
            return $this->availability($t, $user);
        }

        if (preg_match('/(メニュー|料金|値段|いくら|価格|カラー|シェービング|スパ)/u', $t)) {
            $lines = collect($this->tools->menu()['menu'])
                ->map(fn ($m) => "・{$m['name']}（{$m['duration_minutes']}分）¥" . number_format($m['price_yen_tax_included']))
                ->implode("\n");

            return $this->reply("メニューと料金（税込）です。\n{$lines}\nご予約はこちら: {$this->tools->bookingUrl()}", ['get_menu']);
        }

        $faq = $this->tools->faq();
        foreach ([
            '営業時間' => '/(営業|何時|開店|閉店)/u',
            '定休日' => '/(定休|休み|休日)/u',
            '支払い方法' => '/(支払|カード|現金|PayPay|決済)/ui',
            '駐車場' => '/(駐車|車)/u',
            '予約の変更・キャンセル' => '/(キャンセル|変更)/u',
            '住所・アクセス' => '/(住所|場所|アクセス|どこ)/u',
        ] as $key => $pattern) {
            if (preg_match($pattern, $t)) {
                return $this->reply("{$key}：{$faq[$key]}", ['get_shop_faq']);
            }
        }

        return $this->reply(
            "ご質問ありがとうございます。BARBER KAKU（デモ）のAIです。\n例えば次のような質問にお答えできます。\n・明日の午後空いてる？\n・料金を教えて\n・駐車場はある？\n・予約の確認（予約番号と電話番号の下4桁）",
            [],
        );
    }

    private function availability(string $t, LineUser $user): AssistantReply
    {
        $today = CarbonImmutable::today();
        $days = 1;
        $date = $today;
        if (str_contains($t, '明後日') || str_contains($t, 'あさって')) {
            $date = $today->addDays(2);
        } elseif (str_contains($t, '明日') || str_contains($t, 'あした')) {
            $date = $today->addDay();
        } elseif (preg_match('/(\d{1,2})[月\/](\d{1,2})/u', $t, $m)) {
            $date = $today->setDate($today->year, (int) $m[1], (int) $m[2]);
            if ($date < $today) {
                $date = $date->addYear();
            }
        } elseif (! str_contains($t, '今日')) {
            $days = 3;
        }

        $period = match (true) {
            str_contains($t, '午前') || str_contains($t, '朝') => 'morning',
            str_contains($t, '午後') || str_contains($t, '昼') => 'afternoon',
            str_contains($t, '夕方') || str_contains($t, '夜') => 'evening',
            default => 'any',
        };

        $r = $this->tools->run('search_availability', ['date' => $date->toDateString(), 'days' => $days, 'period' => $period], $user);
        if (isset($r['error'])) {
            return $this->reply($r['error'], ['search_availability']);
        }

        $lines = collect($r['days'])->map(function ($d) {
            if ($d['closed']) {
                return "{$d['label']}：定休日";
            }
            $times = $d['available_start_times'];

            return "{$d['label']}：" . ($times ? implode(' / ', array_slice($times, 0, 8)) . (count($times) > 8 ? ' ほか' : '') : '空きなし');
        })->implode("\n");

        return $this->reply("{$r['service']['name']}の空き状況です（開始時刻）。\n{$lines}\nご予約はこちら: {$r['booking_url']}", ['search_availability']);
    }

    private function reply(string $text, array $tools): AssistantReply
    {
        return new AssistantReply($text . self::FOOTER, toolsUsed: $tools, engine: 'mock');
    }
}
