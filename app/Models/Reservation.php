<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public static function generateCode(): string
    {
        do {
            $code = 'R' . strtoupper(Str::random(7));
        } while (self::where('code', $code)->exists());

        return $code;
    }
}
