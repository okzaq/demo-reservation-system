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

    /** この顧客として予約したことのあるLINEの友だち（家族で同じ電話番号を使うと複数になる） */
    public function lineUsers(): HasMany
    {
        return $this->hasMany(LineUser::class);
    }

    /** 電話番号を数字のみに正規化する（名寄せキー） */
    public static function normalizePhone(string $phone): string
    {
        return preg_replace('/\D/', '', mb_convert_kana($phone, 'n'));
    }
}
