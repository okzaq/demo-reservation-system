<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** 公式LINEの友だち（LINEの userId ごとに1行） */
class LineUser extends Model
{
    protected $guarded = [];

    // DB の既定値と同じ値。作成直後（再読込前）のモデルでも正しく判定できるようにする
    protected $attributes = [
        'display_name' => '',
        'picture_url' => '',
        'status' => 'active',
        'ai_enabled' => true,
        'handoff_reason' => '',
    ];

    protected $casts = [
        'ai_enabled' => 'boolean',
        'handoff_requested_at' => 'datetime',
        'followed_at' => 'datetime',
        'unfollowed_at' => 'datetime',
        'last_message_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(LineMessage::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(LineMessage::class)->latestOfMany();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** スタッフの対応待ち（有人対応モードで、最後のメッセージがお客様から） */
    public function scopeWaitingForStaff($query)
    {
        return $query->where('ai_enabled', false)
            ->where('status', 'active')
            ->whereHas('latestMessage', fn ($q) => $q->where('direction', 'in'));
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    /** 表示名（プロフィール未取得なら userId の末尾で代用） */
    public function label(): string
    {
        return $this->display_name !== '' ? $this->display_name : 'LINEユーザー …' . substr($this->line_user_id, -6);
    }

    /**
     * スタッフの対応待ちか（有人対応モードで、最後のメッセージがお客様からのもの）。
     * 一覧で「対応待ち」を目立たせるために使う。
     */
    public function isWaitingForStaff(): bool
    {
        return ! $this->ai_enabled
            && ! $this->isBlocked()
            && $this->latestMessage?->direction === 'in';
    }

    /** 有人対応モードに切り替える（AIからの引き継ぎ・スタッフの手動切替の両方で使う） */
    public function switchToHuman(string $reason = ''): void
    {
        $this->update([
            'ai_enabled' => false,
            'handoff_requested_at' => now(),
            'handoff_reason' => $reason,
        ]);
    }

    public function switchToAi(): void
    {
        $this->update([
            'ai_enabled' => true,
            'handoff_requested_at' => null,
            'handoff_reason' => '',
        ]);
    }
}
