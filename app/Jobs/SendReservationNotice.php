<?php

namespace App\Jobs;

use App\Models\ReservationNotice;
use App\Services\Line\ReservationNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 予約のお知らせを1件送る。失敗したら間をおいて送り直す（Retry-Key が同じなので、二重には届かない） */
class SendReservationNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 30;

    public function __construct(public int $noticeId)
    {
    }

    public function handle(ReservationNotifier $notifier): void
    {
        $notice = ReservationNotice::find($this->noticeId);
        if ($notice && ! $notifier->deliver($notice) && $this->attempts() < $this->tries) {
            $this->release(60 * 5 ** ($this->attempts() - 1)); // 1分・5分・25分後
        }
    }
}
