<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 公式LINE 第2段階：LINEからの予約・キャンセルと、予約のお知らせ */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            // LINEから予約した人（この人だけが、LINEで予約の確認・キャンセルをできる）
            $table->foreignId('line_user_id')->nullable()->constrained('line_users')->nullOnDelete();
            $table->string('cancelled_via', 16)->nullable();   // line（お客様がLINEで）/ shop（お店が管理画面で）
        });

        Schema::table('line_users', function (Blueprint $table) {
            // 本人が前回の予約で入力した内容（次の予約の初期値にする）。
            // 顧客カルテの値は使わない：他人の電話番号を入れた人に、その人の情報を見せないため
            $table->json('booking_profile')->nullable();
        });

        // 予約のお知らせ（Push）の記録。dedupe_key の一意制約で、同じお知らせを二重に送らない
        Schema::create('reservation_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);                        // received / confirmed / cancelled / reminder
            $table->string('dedupe_key', 64)->unique();
            $table->uuid('retry_key');                         // LINE の X-Line-Retry-Key（送り直しても1通しか届かない）
            $table->string('status', 16)->default('pending');  // pending / sent / skipped / failed / dry_run
            $table->string('reason')->default('');             // 送らなかった理由
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_notices');
        Schema::table('line_users', fn (Blueprint $table) => $table->dropColumn('booking_profile'));
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('line_user_id');
            $table->dropColumn('cancelled_via');
        });
    }
};
