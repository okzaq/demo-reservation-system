<?php

namespace App\Services\Line\Ai;

/** AI 応答の結果 */
final class AssistantReply
{
    /**
     * @param list<string> $toolsUsed 使った道具の名前（管理画面の会話ログに表示する）
     */
    public function __construct(
        public readonly string $text,
        public readonly bool $handoff = false,
        public readonly array $toolsUsed = [],
        public readonly string $engine = 'claude',
    ) {
    }
}
