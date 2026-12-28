<?php

namespace App\Services\Line;

/**
 * LIFF（LINEの中で開くWeb画面）の設定。LIFF ID が未設定なら、LINEからの予約の機能は出さない。
 */
class Liff
{
    /** LIFF URL の ?to= で指定できる行き先（ここに無い値は予約画面にする。外部へは飛ばさない） */
    public const DESTINATIONS = [
        'booking' => 'booking.index',
        'reservations' => 'line.reservations',
    ];

    public static function id(): ?string
    {
        return config('line.liff.id') ?: null;
    }

    public static function enabled(): bool
    {
        return self::id() !== null;
    }

    /** IDトークンの検証に使うチャネルID。LIFF ID は「チャネルID-英数字」の形なので、前半から取る */
    public static function channelId(): string
    {
        return (string) (config('line.liff.channel_id') ?: strstr((string) self::id(), '-', true));
    }

    /** LINEの中で開くURL */
    public static function url(string $to = 'booking'): string
    {
        return rtrim((string) config('line.liff.base_url'), '/') . '/' . self::id() . '?to=' . $to;
    }

    public static function destination(?string $to): string
    {
        return route(self::DESTINATIONS[$to] ?? self::DESTINATIONS['booking']);
    }

    /** LIFF ID なしで、架空の友だちとしてログインできるか（ローカルで流れを試すためのもの） */
    public static function allowsDevLogin(): bool
    {
        return ! self::enabled() && app()->environment('local', 'testing');
    }
}
