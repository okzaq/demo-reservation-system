<?php

namespace App\Services\Line;

use App\Exceptions\UserFacingException;
use App\Models\LineMessage;
use App\Models\LineUser;
use Illuminate\Support\Str;

/**
 * 管理画面からのスタッフ返信。
 * お客様のメッセージを受けてすぐ（返信トークンが有効なうち）なら無料の Reply で送り、
 * それ以外は Push で送る。Push は月の残り通数を確認し、上限近くでは送らない。
 */
class StaffReplySender
{
    // 返信トークンを使ってよい時間（受信からの秒数）。余裕をみて短めにしている
    public const REPLY_TOKEN_TTL_SECONDS = 50;

    public function __construct(private LineMessagingClient $line, private PushQuota $quota)
    {
    }

    /** @throws UserFacingException 送れないとき（ブロック中・Push上限・送信失敗） */
    public function send(LineUser $user, string $text): LineMessage
    {
        if (! $user->canReceive()) {
            throw new UserFacingException($user->isBlocked() ? 'ブロックされているため送信できません' : '友だち追加されていないため送信できません');
        }

        $message = ['type' => 'text', 'text' => $text];
        [$delivery, $status] = $this->tryReply($user, $message) ?? $this->push($user, $message);

        // スタッフが返信した会話は有人対応に切り替える（AIが横から答えないように）
        if ($user->ai_enabled) {
            $user->switchToHuman('スタッフが返信');
        }

        $log = $user->messages()->create([
            'direction' => 'out',
            'sender' => 'staff',
            'message_type' => 'text',
            'text' => $text,
            'delivery' => $delivery,
            'status' => $status,
        ]);
        $user->update(['last_message_at' => now()]);

        if ($status === LineMessagingClient::FAILED) {
            throw new UserFacingException('LINEへの送信に失敗しました（ログを確認してください）');
        }

        return $log;
    }

    /** @return array{0: string, 1: string}|null */
    private function tryReply(LineUser $user, array $message): ?array
    {
        $pending = LineMessage::where('line_user_id', $user->id)
            ->where('direction', 'in')
            ->whereNotNull('reply_token')
            ->latest('id')
            ->first();

        // 返信トークンは1回限り。使う・使わないにかかわらず消しておく
        LineMessage::where('line_user_id', $user->id)->whereNotNull('reply_token')->update(['reply_token' => null]);

        if (! $pending || $pending->created_at < now()->subSeconds(self::REPLY_TOKEN_TTL_SECONDS)) {
            return null;
        }

        $status = $this->line->reply($pending->reply_token, [$message]);

        // 期限切れなどで失敗したら Push に回す
        return $status === LineMessagingClient::FAILED ? null : ['reply', $status];
    }

    /** @return array{0: string, 1: string} */
    private function push(LineUser $user, array $message): array
    {
        if ($this->quota->canPush() && $this->quota->staffRemainingToday() === 0) {
            throw new UserFacingException('スタッフ返信の本日の送信数が上限に達しました。お客様からのメッセージ直後なら無料の返信で送れます。');
        }
        if (! $this->quota->canPush()) {
            throw new UserFacingException(sprintf(
                '今月の Push 送信数が上限に近いため送信を止めています（%d / %d 通）。お客様からのメッセージ直後なら無料の返信で送れます。',
                $this->quota->usedThisMonth(), $this->quota->limit(),
            ));
        }

        return ['push', $this->line->push($user->line_user_id, [$message], (string) Str::uuid())];
    }
}
