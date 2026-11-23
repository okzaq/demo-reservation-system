<?php

namespace App\Services\Line;

use App\Models\LineMessage;
use Illuminate\Support\Facades\Cache;

/**
 * Push の月間通数の管理。無料プランは月200通で、超えると送れなくなる。
 *
 * 使った通数は「このアプリが記録した Push 数」と「LINE側の集計（10分キャッシュ）」の
 * 大きいほうを採る。Official Account Manager から手で配信した分も LINE 側の集計には入るため。
 * 上限ちょうどまで使わず、safety_margin ぶんを残して止める。
 */
class PushQuota
{
    public function __construct(private LineMessagingClient $line)
    {
    }

    public function limit(): int
    {
        return (int) config('line.push.monthly_limit');
    }

    /** 実際に止める通数（上限 − 余白） */
    public function stopAt(): int
    {
        return max(0, $this->limit() - (int) config('line.push.safety_margin'));
    }

    public function usedThisMonth(): int
    {
        $local = LineMessage::where('delivery', 'push')
            ->where('status', LineMessagingClient::SENT)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        $remote = Cache::remember('line:push-usage:' . now()->format('Y-m'), now()->addMinutes(10),
            fn () => $this->line->monthlyUsage());

        return max($local, (int) $remote);
    }

    public function remaining(): int
    {
        return max(0, $this->stopAt() - $this->usedThisMonth());
    }

    public function canPush(): bool
    {
        return $this->remaining() > 0;
    }
}
