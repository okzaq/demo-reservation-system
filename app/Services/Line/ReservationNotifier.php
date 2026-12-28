<?php

namespace App\Services\Line;

use App\Jobs\SendReservationNotice;
use App\Models\Reservation;
use App\Models\ReservationNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 予約のお知らせ（受付・確定・お店からのキャンセル・前日）を LINE の Push で送る。
 *
 * Push は無料枠の通数に数えるので、届かない相手や、もう意味のないお知らせには使わない。
 * 送った・送らなかった理由は reservation_notices に残し、管理画面で見られるようにする。
 */
class ReservationNotifier
{
    /** 1件の予約で送るお知らせの上限（前日のお知らせを除く）。ステータスの切り替えの繰り返しで通数を使い切らないため */
    public const MAX_PER_RESERVATION = 5;

    public function __construct(private LineMessagingClient $line, private PushQuota $quota)
    {
    }

    /** お知らせを1件つくり、キューに積む。LINEから取った予約でなければ何もしない */
    public function notify(Reservation $reservation, string $type): ?ReservationNotice
    {
        if (! $reservation->line_user_id) {
            return null;
        }

        $reminder = $type === ReservationNotice::REMINDER;
        if (! $reminder && $reservation->notices()->where('type', '!=', ReservationNotice::REMINDER)->count() >= self::MAX_PER_RESERVATION) {
            Log::warning('[LINE] お知らせの上限に達したため送りません', ['reservation_id' => $reservation->id, 'type' => $type]);

            return null;
        }

        // 前日のお知らせは何度実行しても1回だけ。それ以外は、変更のたびに1回
        $key = $reminder ? "reminder:{$reservation->id}:{$reservation->date->toDateString()}" : (string) Str::ulid();
        $notice = ReservationNotice::createOrFirst(['dedupe_key' => $key], [
            'reservation_id' => $reservation->id,
            'type' => $type,
            'retry_key' => (string) Str::uuid(),
        ]);
        if (! $notice->wasRecentlyCreated) {
            // 前日のお知らせが送れないまま残っていたら、時間をおいて積み直す（Retry-Key が同じなので二重には届かない）。
            // 40分待つのは、ジョブ自身の送り直し（最長で約31分）と重ねないため
            if (! in_array($notice->status, ['pending', 'failed'], true) || $notice->updated_at > now()->subMinutes(40)) {
                return null;
            }
            $notice->touch();
        }

        // キューに積めなくても、予約やステータスの変更は成立させる
        rescue(fn () => SendReservationNotice::dispatch($notice->id));

        return $notice;
    }

    /** 実際に送る（ジョブから呼ばれる）。送り直せば届く見込みがあるときだけ false を返す */
    public function deliver(ReservationNotice $notice): bool
    {
        if (! in_array($notice->status, ['pending', 'failed'], true)) {
            return true;
        }

        $reservation = $notice->reservation()->with(['service', 'customer', 'lineUser'])->first();
        if ($reason = $this->reasonToSkip($notice, $reservation)) {
            $notice->update(['status' => 'skipped', 'reason' => $reason]);

            return true;
        }

        $user = $reservation->lineUser;
        $message = new ReservationMessage($notice->type, $reservation);
        $status = $this->line->push($user->line_user_id, [$message->toFlex()], $notice->retry_key);
        $notice->update(['status' => $status]);

        if ($status === LineMessagingClient::FAILED) {
            return false;
        }

        $user->messages()->create([
            'direction' => 'out',
            'sender' => 'system',
            'message_type' => 'notice',
            'text' => $message->toText(),
            'delivery' => 'push',
            'status' => $status,
        ]);
        $user->update(['last_message_at' => now()]);

        return true;
    }

    /** 送った、またはこれから送れる見込みか（送れないのに「お知らせします」と画面に出さないため） */
    public function willReach(ReservationNotice $notice): bool
    {
        return match ($notice->status) {
            LineMessagingClient::SENT, LineMessagingClient::DRY_RUN => true,
            'pending' => $this->reasonToSkip($notice, $notice->reservation) === null,
            default => false,
        };
    }

    /** 送る直前にもう一度確かめる（キューが遅れている間に、予約や友だちの状態が変わることがある） */
    private function reasonToSkip(ReservationNotice $notice, Reservation $reservation): ?string
    {
        $user = $reservation->lineUser;
        if (! $user?->canReceive()) {
            return $user ? $user->friendLabel() : 'LINEの友だちが見つからない';
        }

        $stale = ! $reservation->startsAtDateTime()->isFuture() || match ($notice->type) {
            ReservationNotice::CANCELLED => $reservation->status !== 'cancelled',
            ReservationNotice::CONFIRMED => $reservation->status !== 'confirmed',
            ReservationNotice::REMINDER => ! $reservation->isUpcoming()
                || $reservation->date->toDateString() !== CarbonImmutable::tomorrow()->toDateString(),
            // 送る前にお店が確定していたら、「確定しだいお知らせします」は送らない
            ReservationNotice::RECEIVED => ! $reservation->isUpcoming() || $reservation->status !== 'pending',
            default => ! $reservation->isUpcoming(),
        };
        if ($stale) {
            return '予約の状態が変わった';
        }

        if ($this->reachedDailyLimit($notice, $user->id)) {
            return '本日のお知らせの上限';
        }

        // 受付のお知らせは予約完了の画面と同じ内容なので、残りが少なくなったら先に止める
        return $this->quota->canPush(important: $notice->type !== ReservationNotice::RECEIVED)
            ? null
            : '今月のPushの上限';
    }

    /**
     * 1日の上限。予約とキャンセルの繰り返しや、公開デモの管理画面での切り替えで、通数を使い切られないようにする。
     * 前日のお知らせは1予約1回しか送らないので数えない。お店からのキャンセルとその取り消しは、届かないと困るため1.5倍まで送る。
     */
    private function reachedDailyLimit(ReservationNotice $notice, int $lineUserId): bool
    {
        if ($notice->type === ReservationNotice::REMINDER) {
            return false;
        }

        $scale = in_array($notice->type, [ReservationNotice::CANCELLED, ReservationNotice::RESTORED], true) ? 1.5 : 1;
        $sentToday = ReservationNotice::where('type', '!=', ReservationNotice::REMINDER)
            ->where('status', LineMessagingClient::SENT)
            ->where('created_at', '>=', today());

        return (clone $sentToday)->count() >= config('line.push.notice_daily_limit') * $scale
            || $sentToday->whereHas('reservation', fn ($q) => $q->where('line_user_id', $lineUserId))->count()
                >= config('line.push.notice_daily_limit_per_user') * $scale;
    }
}
