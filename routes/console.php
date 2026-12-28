<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// LINE Webhook の二重処理防止用の記録を14日で消す（cron で schedule:run を毎分動かす前提）
Schedule::command('model:prune')->daily();

// 前日のお知らせ。サーバーが止まっていた時間があっても送れるよう、18時台〜20時台に繰り返す（送るのは1予約1回だけ）
Schedule::command('line:remind')->everyTenMinutes()->between('18:00', '20:55');
