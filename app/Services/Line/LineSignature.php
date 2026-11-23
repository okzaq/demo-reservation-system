<?php

namespace App\Services\Line;

/** Webhook の署名（X-Line-Signature）の作成と検証 */
class LineSignature
{
    /** リクエスト本文をチャネルシークレットで HMAC-SHA256 → Base64 */
    public static function sign(string $body, string $channelSecret): string
    {
        return base64_encode(hash_hmac('sha256', $body, $channelSecret, true));
    }

    public static function verify(string $body, ?string $signature, ?string $channelSecret): bool
    {
        if (blank($signature) || blank($channelSecret)) {
            return false;
        }

        // 比較にかかる時間から署名を推測されないよう hash_equals で比べる
        return hash_equals(self::sign($body, $channelSecret), $signature);
    }
}
