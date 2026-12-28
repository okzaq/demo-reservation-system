<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // text 列の既定値は、MySQL 8 では式の形 ('') でないと付けられない
        // 施術メニュー
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('duration_minutes');   // 所要時間（30分単位）
            $table->unsignedInteger('price');              // 税込
            $table->string('description')->default('');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // 顧客（予約時に電話番号で名寄せする）
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('kana')->default('');
            $table->string('phone');
            $table->string('email')->default('');
            $table->text('note')->default(DB::raw("('')"));             // カルテメモ（管理画面から記入）
            $table->timestamps();
            $table->index('phone');
        });

        // 予約
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();          // 予約番号（顧客への案内用）
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('service_id')->constrained();
            $table->date('date');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('status')->default('pending');  // pending / confirmed / done / cancelled
            $table->text('request_note')->default(DB::raw("('')"));     // 顧客からの要望
            $table->timestamps();
            $table->index(['date', 'status']);
        });

        // 送信メールのログ（デモでは実送信せず、ここに記録して画面で確認する）
        Schema::create('mail_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->nullable()->constrained();
            $table->string('to');
            $table->string('subject');
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_logs');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('services');
    }
};
