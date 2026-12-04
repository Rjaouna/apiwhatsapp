<?php

namespace App\Integration;

interface ConversationAssistant
{
    /** @return array{draft: ?string, handoff: bool, order: ?array{language: string, summary: string}, inputTokens: int, outputTokens: int} */
    public function propose(int $conversationId): array;
}

