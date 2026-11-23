<?php

namespace App\Services\Line;

use App\Models\LineMessage;
use App\Models\LineUser;

/**
 * AI 応答の回数制限（公開デモの悪用・費用の暴走を防ぐ）。
 * 1人1日の上限と、全体の1日の上限の2段で止める。回数は会話ログのAI応答数で数える。
 */
class AiUsageLimiter
{
    public const OK = 'ok';
    public const USER_LIMIT = 'user_limit';
    public const TOTAL_LIMIT = 'total_limit';

    public function check(LineUser $user): string
    {
        if ($this->totalToday() >= (int) config('line.ai.daily_limit_total')) {
            return self::TOTAL_LIMIT;
        }
        if ($this->userToday($user) >= (int) config('line.ai.daily_limit_per_user')) {
            return self::USER_LIMIT;
        }

        return self::OK;
    }

    public function userToday(LineUser $user): int
    {
        return LineMessage::where('line_user_id', $user->id)
            ->where('sender', 'ai')
            ->where('created_at', '>=', today())
            ->count();
    }

    public function totalToday(): int
    {
        return LineMessage::where('sender', 'ai')
            ->where('created_at', '>=', today())
            ->count();
    }
}
