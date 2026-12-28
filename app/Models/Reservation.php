<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Reservation extends Model
{
    protected $guarded = [];

    protected $casts = [
        'date' => 'date',
    ];

    public const STATUSES = [
        'pending'   => '受付',
        'confirmed' => '確定',
        'done'      => '来店済',
        'cancelled' => 'キャンセル',
    ];

    /** 枠を塞ぐステータス（キャンセル以外） */
    public const BLOCKING_STATUSES = ['pending', 'confirmed', 'done'];

    /** これから来店するステータス */
    public const ACTIVE_STATUSES = ['pending', 'confirmed'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** LINEから予約した人（Web予約なら null） */
    public function lineUser(): BelongsTo
    {
        return $this->belongsTo(LineUser::class);
    }

    public function notices(): HasMany
    {
        return $this->hasMany(ReservationNotice::class);
    }

    /** MySQL の time 型は「11:00:00」で返るため、秒を落としてどの環境でも「11:00」にそろえる */
    protected function startsAt(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? null : substr($value, 0, 5));
    }

    protected function endsAt(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? null : substr($value, 0, 5));
    }

    /** これから来店する予約（日時の早い順） */
    public function scopeUpcoming($query)
    {
        $now = CarbonImmutable::now();

        return $query->whereIn('status', self::ACTIVE_STATUSES)
            ->where(fn ($q) => $q
                ->whereDate('date', '>', $now->toDateString())
                ->orWhere(fn ($today) => $today
                    ->whereDate('date', $now->toDateString())
                    ->where('starts_at', '>', $now->format('H:i'))))
            ->orderBy('date')
            ->orderBy('starts_at');
    }

    public function startsAtDateTime(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->date->toDateString() . ' ' . $this->starts_at);
    }

    public function isUpcoming(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true) && $this->startsAtDateTime()->isFuture();
    }

    /** お客様がLINEからキャンセルできるか（前日まで。当日はお店の準備があるため電話で受ける） */
    public function isCancellableOnline(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true)
            && $this->date->toDateString() > CarbonImmutable::today()->toDateString();
    }

    public function dateTimeLabel(): string
    {
        return $this->date->isoFormat('YYYY年M月D日(ddd)') . " {$this->starts_at}〜{$this->ends_at}";
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /**
     * 予約番号と電話番号の下4桁が、両方とも合う予約。
     * どちらが違うかは呼び出し側に伝えない（総当たりで予約番号を探られないように）。
     */
    public static function findByCodeAndPhone(string $code, string $phoneLast4): ?self
    {
        $last4 = Customer::normalizePhone($phoneLast4);
        $reservation = self::with(['customer', 'service'])
            ->where('code', strtoupper(trim(mb_convert_kana($code, 'as'))))
            ->first();

        return $reservation && strlen($last4) === 4 && str_ends_with($reservation->customer->phone, $last4)
            ? $reservation
            : null;
    }

    public static function generateCode(): string
    {
        do {
            $code = 'R' . strtoupper(Str::random(7));
        } while (self::where('code', $code)->exists());

        return $code;
    }
}
