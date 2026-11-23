<?php

namespace App\Jobs;

use App\Services\Line\LineEventHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Webhook イベント1件をキューで処理する（Webhook 自体はすぐ 200 を返す） */
class ProcessLineEvent implements ShouldQueue
{
    use Queueable;

    // 返信トークンは1回しか使えず、やり直しても返信できないため再試行しない
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public array $event)
    {
    }

    public function handle(LineEventHandler $handler): void
    {
        $handler->handle($this->event);
    }
}
