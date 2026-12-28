<?php

namespace App\Models;

use App\Exceptions\UserFacingException;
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
        'booking_profile' => 'array',
    ];

    /** 友だちの状態。not_friend は、予約画面だけを開いて友だち追加していない人 */
    public const STATUSES = [
        'active' => '友だち',
        'blocked' => 'ブロック中',
        'not_friend' => '友だち未追加',
    ];

    /** スタッフの対応に関わらない記録（ボタン操作・自動の案内・お知らせ） */
    private const NOT_TALK_TYPES = ['postback', 'follow', 'unfollow', 'booking', 'cancel', 'notice', LineMessage::HANDOFF];

    public function messages(): HasMany
    {
        return $this->hasMany(LineMessage::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(LineMessage::class)->latestOfMany();
    }

    /**
     * お客様・AI・スタッフの、いちばん新しい発言。
     * 自動の案内や予約のお知らせは除く（スタッフを待っている間に送られても「対応待ち」を消さないため）。
     */
    public function latestTalk(): HasOne
    {
        return $this->hasOne(LineMessage::class)->ofMany(['id' => 'max'], fn ($q) => $q
            ->where('sender', '!=', 'system')
            ->whereNotIn('message_type', self::NOT_TALK_TYPES));
    }

    /** LINEから取った予約 */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** スタッフの対応待ち（有人対応モードで、最後の発言がお客様から。引き継いだ直後も含む） */
    public function scopeWaitingForStaff($query)
    {
        return $query->where('ai_enabled', false)
            ->where('status', 'active')
            ->whereHas('latestTalk', fn ($q) => $q->where('direction', 'in'));
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    /** こちらからメッセージを送って届く相手か */
    public function canReceive(): bool
    {
        return $this->status === 'active';
    }

    public function friendLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** @throws UserFacingException これからの予約が、LINEで同時に持てる件数に達しているとき */
    public function ensureCanAddReservation(): void
    {
        $max = (int) config('line.max_upcoming_reservations');
        if ($this->reservations()->upcoming()->count() >= $max) {
            throw new UserFacingException("LINEで同時に持てる予約は{$max}件までです。先の予約が終わるか、キャンセルしてからお試しください");
        }
    }

    /** 予約画面での操作を、会話ログに残す（スタッフが会話の流れで気づけるように） */
    public function recordAction(string $type, string $text): void
    {
        $this->messages()->create(['direction' => 'in', 'sender' => 'user', 'message_type' => $type, 'text' => $text]);
        $this->update(['last_message_at' => now()]);
    }

    /** 予約で入力した内容と、名寄せした顧客カルテを覚えておく */
    public function rememberBooking(Customer $customer, array $input): void
    {
        $this->update([
            'customer_id' => $customer->id,
            'booking_profile' => [
                'name' => (string) ($input['name'] ?? ''),
                'kana' => (string) ($input['kana'] ?? ''),
                'phone' => (string) ($input['phone'] ?? ''),
                'email' => (string) ($input['email'] ?? ''),
            ],
        ]);
    }

    /** 表示名（プロフィール未取得なら userId の末尾で代用） */
    public function label(): string
    {
        return $this->display_name !== '' ? $this->display_name : 'LINEユーザー …' . substr($this->line_user_id, -6);
    }

    /**
     * スタッフの対応待ちか（有人対応モードで、最後の発言がお客様からのもの）。
     * 一覧で「対応待ち」を目立たせるために使う。
     */
    public function isWaitingForStaff(): bool
    {
        return ! $this->ai_enabled
            && $this->canReceive()
            && $this->latestTalk?->direction === 'in';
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
