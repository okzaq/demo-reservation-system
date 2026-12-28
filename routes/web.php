<?php

use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LineConversationController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\MailLogController;
use App\Http\Controllers\Admin\ReservationController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\LiffController;
use App\Http\Controllers\LineReservationController;
use Illuminate\Support\Facades\Route;

// ---- 顧客向け（予約フロー）----
Route::get('/', [BookingController::class, 'index'])->name('booking.index');
Route::get('/booking/{service}/slots', [BookingController::class, 'slots'])->name('booking.slots');
Route::get('/booking/{service}/form', [BookingController::class, 'form'])->name('booking.form');
Route::post('/booking/{service}', [BookingController::class, 'store'])->name('booking.store');
Route::get('/booking/complete/{code}', [BookingController::class, 'complete'])->name('booking.complete');

// ---- LINEの中で開く画面（LIFF）----
// LIFF のエンドポイントURLは https://<ドメイン>/liff
Route::get('/liff', [LiffController::class, 'entry'])->name('liff.entry');
Route::post('/liff/login', [LiffController::class, 'login'])->middleware('throttle:20,1')->name('liff.login');
Route::post('/liff/dev-login', [LiffController::class, 'devLogin'])->name('liff.dev_login');
Route::post('/liff/logout', [LiffController::class, 'logout'])->name('liff.logout');
Route::get('/line/reservations', [LineReservationController::class, 'index'])->name('line.reservations');
Route::post('/line/reservations', [LineReservationController::class, 'attach'])->middleware('throttle:10,1')->name('line.reservations.attach');
Route::post('/line/reservations/{code}/cancel', [LineReservationController::class, 'cancel'])->name('line.reservations.cancel');

// ---- 管理画面 ----
Route::prefix('admin')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');

    Route::middleware('auth')->group(function () {
        Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
        Route::get('/', [DashboardController::class, 'index'])->name('admin.dashboard');

        Route::get('/reservations', [ReservationController::class, 'index'])->name('admin.reservations');
        Route::patch('/reservations/{reservation}/status', [ReservationController::class, 'updateStatus'])
            ->name('admin.reservations.status');

        Route::get('/customers', [CustomerController::class, 'index'])->name('admin.customers');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('admin.customers.show');
        Route::patch('/customers/{customer}/note', [CustomerController::class, 'updateNote'])
            ->name('admin.customers.note');

        Route::get('/mail-logs', [MailLogController::class, 'index'])->name('admin.mail_logs');

        // LINE会話（会話ログ・有人対応の切り替え・スタッフ返信）
        Route::get('/line', [LineConversationController::class, 'index'])->name('admin.line');
        Route::get('/line/{lineUser}', [LineConversationController::class, 'show'])->name('admin.line.show');
        Route::patch('/line/{lineUser}/mode', [LineConversationController::class, 'updateMode'])->name('admin.line.mode');
        Route::post('/line/{lineUser}/reply', [LineConversationController::class, 'reply'])->name('admin.line.reply');
    });
});
