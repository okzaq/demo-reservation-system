<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// LINE Webhook の二重処理防止用の記録を14日で消す（cron で schedule:run を毎分動かす前提）
Schedule::command('model:prune')->daily();
