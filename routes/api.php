<?php

use App\Http\Controllers\LineWebhookController;
use Illuminate\Support\Facades\Route;

// LINE Messaging API の Webhook（LINE Developers コンソールの Webhook URL に https://<ドメイン>/api/line/webhook を設定）
Route::post('/line/webhook', LineWebhookController::class)->name('line.webhook');
