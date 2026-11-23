<?php

namespace App\Services\Line\Ai;

use App\Models\LineUser;

/**
 * お客様のメッセージに答える AI。
 * ANTHROPIC_API_KEY があれば ClaudeShopAssistant、なければ MockShopAssistant が使われる
 * （AppServiceProvider で切り替え）。
 */
interface ShopAssistant
{
    /**
     * @param list<array{role: 'user'|'assistant', content: string}> $history 直近の会話（古い順・今回のメッセージを含む）
     */
    public function respond(LineUser $user, array $history): AssistantReply;
}
