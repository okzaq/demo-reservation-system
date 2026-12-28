<?php

namespace App\Services;

use App\Exceptions\UserFacingException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * 枠の空きを変える処理（予約・キャンセル・キャンセルの取り消し）を、1件ずつ順番に行う。
 *
 * トランザクション内で空きを見直すだけでは、MySQL で2件が同時に「空いている」と判定して重なることがある
 * （まだ確定していない相手の予約は見えないため）。1席だけの店で予約の数も少ないので、店全体で1つの鍵にしている。
 */
class ReservationLock
{
    public static function run(Closure $callback): mixed
    {
        try {
            return Cache::lock('reservations', 10)->block(5, $callback);
        } catch (LockTimeoutException) {
            throw new UserFacingException('ただいま混み合っています。少し時間をおいて、もう一度お試しください');
        }
    }
}
