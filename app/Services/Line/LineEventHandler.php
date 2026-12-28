<?php

namespace App\Services\Line;

use App\Models\LineMessage;
use App\Models\LineUser;
use App\Models\Reservation;
use App\Services\Line\Ai\AssistantReply;
use App\Services\Line\Ai\ShopAssistant;
use App\Services\Line\Ai\ShopTools;

/**
 * Webhook イベント1件の処理（キューのジョブから呼ばれる）。
 * follow / unfollow / message / postback を扱う。ボットの応答はすべて Reply API（無料）で返す。
 */
class LineEventHandler
{
    public const GREETING = "友だち追加ありがとうございます。\n理容室 BARBER KAKU の公式LINE（自主制作デモ）です。\n\n下のメニューから予約・料金の確認ができます。「明日の午後空いてる？」のように送ると、AIが空き状況などにお答えします。\n\n※架空の店舗のデモです。送られた内容とLINEの表示名は、公開しているデモの管理画面に表示されます。本物の氏名・電話番号などの個人情報は送らないでください。";
    public const HANDOFF_MESSAGE = "担当スタッフにおつなぎします。スタッフからこのトークでお返事しますので、少々お待ちください。\n（自主制作デモのため、お返事できない場合があります）";
    public const USER_LIMIT_MESSAGE = "本日のAIへのご質問は上限に達しました。明日またお試しください。\nメニュー・料金とご予約は、下のメニューからいつでもご覧いただけます。";
    public const TOTAL_LIMIT_MESSAGE = "ただいまAIへのご質問が混み合っているため、本日の受付を終了しました。\nメニュー・料金とご予約は、下のメニューからご覧いただけます。";
    public const NON_TEXT_MESSAGE = 'メッセージありがとうございます。AIはテキストのご質問にお答えします。文字でお送りください。';

    public function __construct(
        private LineMessagingClient $line,
        private ShopAssistant $assistant,
        private AiUsageLimiter $limiter,
        private ShopTools $tools,
    ) {
    }

    public function handle(array $event): void
    {
        // 1対1のトーク以外（グループ等）は扱わない
        $userId = $event['source']['userId'] ?? null;
        if (($event['source']['type'] ?? '') !== 'user' || ! $userId) {
            return;
        }

        match ($event['type'] ?? '') {
            'follow' => $this->follow($event, $userId),
            'unfollow' => $this->unfollow($userId),
            'message' => $this->message($event, $userId),
            'postback' => $this->postback($event, $userId),
            default => null,
        };
    }

    private function follow(array $event, string $userId): void
    {
        // 予約画面（LIFF）のログインと同時に来ることがあるので、LINE に問い合わせる前に行を作っておく
        $user = LineUser::firstOrCreate(['line_user_id' => $userId]);
        $user->update(['status' => 'active', 'followed_at' => now(), 'unfollowed_at' => null]);
        if ($profile = $this->line->profile($userId)) {
            $user->display_name = (string) ($profile['displayName'] ?? '');
            $user->picture_url = (string) ($profile['pictureUrl'] ?? '');
        }
        $user->save();

        $unblocked = (bool) ($event['follow']['isUnblocked'] ?? false);
        $this->record($user, 'in', 'user', 'follow', $unblocked ? '（ブロック解除）' : '（友だち追加）');
        $this->reply($user, $event['replyToken'] ?? null, self::GREETING, 'system');
    }

    private function unfollow(string $userId): void
    {
        $user = LineUser::firstOrCreate(['line_user_id' => $userId]);
        $user->update(['status' => 'blocked', 'unfollowed_at' => now()]);
        $this->record($user, 'in', 'user', 'unfollow', '（ブロック）');
    }

    private function message(array $event, string $userId): void
    {
        $user = $this->user($userId);
        $message = $event['message'] ?? [];
        $type = (string) ($message['type'] ?? 'unknown');
        $replyToken = $event['replyToken'] ?? null;

        if ($type !== 'text') {
            // 有人対応中は返信トークンを残す（スタッフが無料の Reply で返せるように）
            $this->record($user, 'in', 'user', $type, replyToken: $user->ai_enabled ? null : $replyToken, text: match ($type) {
                'sticker' => '（スタンプ）',
                'image' => '（画像）',
                'video' => '（動画）',
                'audio' => '（音声）',
                'location' => '（位置情報）',
                default => "（{$type}）",
            });
            if ($user->ai_enabled) {
                $this->reply($user, $replyToken, self::NON_TEXT_MESSAGE, 'system');
            }

            return;
        }

        $text = mb_substr((string) ($message['text'] ?? ''), 0, 2000);

        // 有人対応モード：AIは返信しない。返信トークンを残し、スタッフが早めに返せば無料の Reply で送れるようにする
        if (! $user->ai_enabled) {
            $this->record($user, 'in', 'user', 'text', $text, replyToken: $replyToken);

            return;
        }

        $this->record($user, 'in', 'user', 'text', $text);

        $limit = $this->limiter->check($user);
        if ($limit !== AiUsageLimiter::OK) {
            $this->reply($user, $replyToken, $limit === AiUsageLimiter::USER_LIMIT ? self::USER_LIMIT_MESSAGE : self::TOTAL_LIMIT_MESSAGE, 'system', ['limit' => $limit]);

            return;
        }

        $this->line->showLoading($userId);
        $answer = $this->assistant->respond($user, $this->history($user));
        $this->replyWithAnswer($user->fresh(), $replyToken, $answer);
    }

    private function replyWithAnswer(LineUser $user, ?string $replyToken, AssistantReply $answer): void
    {
        $meta = ['engine' => $answer->engine, 'tools' => $answer->toolsUsed];

        if ($answer->handoff) {
            $this->reply($user, $replyToken, self::HANDOFF_MESSAGE, 'ai', $meta + ['handoff' => true], type: LineMessage::HANDOFF);

            return;
        }

        // API エラー時の定型文は AI の回数に数えない（sender=system）
        $this->reply($user, $replyToken, $answer->text, $answer->engine === 'error' ? 'system' : 'ai', $meta);
    }

    private function postback(array $event, string $userId): void
    {
        $user = $this->user($userId);
        parse_str((string) ($event['postback']['data'] ?? ''), $data);
        $action = (string) ($data['action'] ?? '');
        $replyToken = $event['replyToken'] ?? null;

        $this->record($user, 'in', 'user', 'postback', '［' . (LineRichMenu::LABELS[$action] ?? $action) . '］');

        match ($action) {
            'menu' => $this->reply($user, $replyToken, $this->menuText(), 'system'),
            'my_reservation' => $this->myReservations($user, $replyToken),
            'ask_ai' => $this->reply($user, $replyToken,
                "ご質問をどうぞ。AIが空き状況・メニュー・お店のことにお答えします。\n人と話したいときは「スタッフと話したい」と送ってください。", 'system',
                quickReplies: ['明日の午後空いてる？', '料金を教えて', '駐車場はある？']),
            default => null,
        };
    }

    /** 「予約の確認・キャンセル」：LINEから取った予約を見せ、キャンセルは予約の画面で受ける */
    private function myReservations(LineUser $user, ?string $replyToken): void
    {
        $byCode = '予約番号（Rから始まる8文字）と、予約時の電話番号の下4桁を送ってください。' . "\n例：RAB12CD3 1234";

        if (! Liff::enabled()) {
            $this->reply($user, $replyToken, "予約の確認は、{$byCode}\n\n変更・キャンセルはお電話で承っています。", 'system');

            return;
        }

        $reservations = $user->reservations()->upcoming()->with('service')->limit(5)->get();
        if ($reservations->isEmpty()) {
            $url = Liff::url('reservations');
            $this->reply($user, $replyToken,
                "LINEから取った、これからのご予約はありません。\n\nWebで取ったご予約は、{$byCode}\n\n下の画面で登録すると、LINEでキャンセルでき、前日のお知らせも届きます。\n{$url}", 'system');

            return;
        }

        $title = "これからのご予約（{$reservations->count()}件）";
        $lead = 'キャンセルは前日まで、下のボタンから承ります。';
        $text = $reservations
            ->map(fn (Reservation $r) => "・{$r->dateTimeLabel()} {$r->service->name}（{$r->statusLabel()}・{$r->code}）")
            ->prepend($title)->push($lead)->implode("\n");
        $this->reply($user, $replyToken, $text, 'system',
            flex: ReservationMessage::flex($title, $title, $lead, $reservations->all(), ['予約の確認・キャンセル', 'reservations']));
    }

    // ---- 共通 ----

    private function user(string $userId): LineUser
    {
        $user = LineUser::firstOrCreate(['line_user_id' => $userId], ['followed_at' => now()]);
        if ($user->display_name === '' && $profile = $this->line->profile($userId)) {
            $user->update([
                'display_name' => (string) ($profile['displayName'] ?? ''),
                'picture_url' => (string) ($profile['pictureUrl'] ?? ''),
            ]);
        }
        // メッセージが届いた＝こちらからも送れる状態になっている
        if (! $user->canReceive()) {
            $user->update(['status' => 'active', 'unfollowed_at' => null]);
        }

        return $user;
    }

    /** AI に渡す直近の会話（古い順）。スタッフの返信は分かるように印をつける */
    private function history(LineUser $user): array
    {
        return LineMessage::where('line_user_id', $user->id)
            ->whereIn('message_type', ['text', LineMessage::HANDOFF])
            ->latest('id')
            ->limit((int) config('line.ai.history_messages'))
            ->get()
            ->reverse()
            ->map(fn (LineMessage $m) => [
                'role' => $m->direction === 'in' ? 'user' : 'assistant',
                'content' => $m->sender === 'staff' ? "［スタッフからの返信］{$m->text}" : $m->text,
            ])
            ->values()
            ->all();
    }

    private function menuText(): string
    {
        $lines = collect($this->tools->menu()['menu'])
            ->map(fn ($m) => "・{$m['name']}（{$m['duration_minutes']}分）¥" . number_format($m['price_yen_tax_included']) . "\n　{$m['description']}")
            ->implode("\n");

        return "メニュー・料金（税込）\n{$lines}\n\nご予約はこちら\n{$this->tools->bookingUrl()}";
    }

    /** Reply API で返信し、会話ログに残す。$flex があれば LINE にはそちらを送り、ログには $text を残す */
    private function reply(LineUser $user, ?string $replyToken, string $text, string $sender, array $meta = [], array $quickReplies = [],
        string $type = 'text', ?array $flex = null): void
    {
        $text = mb_substr($text, 0, 5000); // LINE のテキストの上限
        $message = $flex ?? ['type' => 'text', 'text' => $text];
        if ($quickReplies) {
            $message['quickReply'] = ['items' => array_map(fn ($label) => [
                'type' => 'action',
                'action' => ['type' => 'message', 'label' => mb_substr($label, 0, 20), 'text' => $label],
            ], $quickReplies)];
        }

        $status = $replyToken ? $this->line->reply($replyToken, [$message]) : LineMessagingClient::FAILED;

        $this->record($user, 'out', $sender, $type, $text, 'reply', $status, meta: $meta ?: null);
    }

    private function record(LineUser $user, string $direction, string $sender, string $type, string $text,
        ?string $delivery = null, ?string $status = null, ?string $replyToken = null, ?array $meta = null): LineMessage
    {
        $message = $user->messages()->create([
            'direction' => $direction,
            'sender' => $sender,
            'message_type' => $type,
            'text' => $text,
            'delivery' => $delivery,
            'status' => $status,
            'reply_token' => $replyToken,
            'meta' => $meta,
        ]);
        $user->update(['last_message_at' => now()]);

        return $message;
    }
}
