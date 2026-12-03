<?php

namespace App\Integration;

interface ConversationAssistant
{
    /** @return array{draft: ?string, handoff: bool, inputTokens: int, outputTokens: int} */
    public function propose(int $conversationId): array;
}

