<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** LINEの会話ログ（受信・AI応答・スタッフ返信・システム応答） */
class LineMessage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
    ];

    /** 「スタッフにおつなぎします」の返信。これを送ってもスタッフの対応待ちは続く */
    public const HANDOFF = 'handoff';

    public const SENDERS = [
        'user' => 'お客様',
        'ai' => 'AI',
        'staff' => 'スタッフ',
        'system' => '自動応答',
    ];

    public const STATUSES = [
        'sent' => '送信済み',
        'failed' => '送信失敗',
        'dry_run' => '未送信（LINE未接続）',
    ];

    public function lineUser(): BelongsTo
    {
        return $this->belongsTo(LineUser::class);
    }

    public function senderLabel(): string
    {
        return self::SENDERS[$this->sender] ?? $this->sender;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? '';
    }
}
