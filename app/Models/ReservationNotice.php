<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** LINE で送る予約のお知らせ1件（送信の結果も残す） */
class ReservationNotice extends Model
{
    public const RECEIVED = 'received';
    public const CONFIRMED = 'confirmed';
    public const CANCELLED = 'cancelled';
    public const RESTORED = 'restored';
    public const REMINDER = 'reminder';

    public const TYPES = [
        self::RECEIVED => '受付',
        self::CONFIRMED => '確定',
        self::CANCELLED => 'お店からのキャンセル',
        self::RESTORED => 'キャンセルの取り消し',
        self::REMINDER => '前日のお知らせ',
    ];

    public const STATUSES = [
        'pending' => '送信待ち',
        'sent' => '送信済み',
        'skipped' => '送らなかった',
        'failed' => '送信失敗',
        'dry_run' => '未送信（LINE未接続）',
    ];

    protected $guarded = [];

    protected $attributes = [
        'status' => 'pending',
        'reason' => '',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function label(): string
    {
        return (self::TYPES[$this->type] ?? $this->type) . '：' . (self::STATUSES[$this->status] ?? $this->status)
            . ($this->reason !== '' ? "（{$this->reason}）" : '');
    }
}
