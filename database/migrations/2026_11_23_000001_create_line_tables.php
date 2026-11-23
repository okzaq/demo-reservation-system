<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 公式LINEの友だち（LINEの userId ごとに1行）
        Schema::create('line_users', function (Blueprint $table) {
            $table->id();
            $table->string('line_user_id', 64)->unique();
            $table->string('display_name')->default('');
            $table->string('picture_url', 512)->default('');
            $table->string('status')->default('active');     // active（友だち）/ blocked（ブロック中）
            $table->boolean('ai_enabled')->default(true);      // false = 有人対応モード（AIは返信しない）
            $table->timestamp('handoff_requested_at')->nullable(); // AIが人への引き継ぎを決めた日時
            $table->string('handoff_reason')->default('');
            $table->foreignId('customer_id')->nullable()->constrained(); // 顧客カルテとの結びつけ（第2段階で使う）
            $table->timestamp('followed_at')->nullable();
            $table->timestamp('unfollowed_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index('last_message_at');
        });

        // 会話ログ（受信・AI応答・スタッフ返信・システム応答）
        Schema::create('line_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_user_id')->constrained('line_users')->cascadeOnDelete();
            $table->string('direction', 8);                  // in / out
            $table->string('sender', 16);                    // user / ai / staff / system
            $table->string('message_type', 16)->default('text'); // text / sticker / image / postback / follow など
            $table->text('text');
            $table->string('delivery', 8)->nullable();       // reply / push（送信のみ）
            $table->string('status', 16)->nullable();        // sent / failed / dry_run（送信のみ）
            $table->string('reply_token')->nullable();       // 受信時の返信用トークン（AIが使わなかった場合にスタッフ返信で使う）
            $table->json('meta')->nullable();                // AIが使った道具など
            $table->timestamps();
            $table->index(['line_user_id', 'id']);
            $table->index(['sender', 'created_at']);
            $table->index(['delivery', 'created_at']);
        });

        // Webhook の二重処理防止（webhookEventId を一意キーで記録）
        Schema::create('line_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('webhook_event_id', 64)->unique();
            $table->string('event_type', 32);
            $table->boolean('is_redelivery')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_webhook_events');
        Schema::dropIfExists('line_messages');
        Schema::dropIfExists('line_users');
    }
};
