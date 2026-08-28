<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $guarded = [];

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /** 電話番号を数字のみに正規化する（名寄せキー） */
    public static function normalizePhone(string $phone): string
    {
        return preg_replace('/\D/', '', mb_convert_kana($phone, 'n'));
    }
}
