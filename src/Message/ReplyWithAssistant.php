<?php

namespace App\Message;

final readonly class ReplyWithAssistant
{
    public function __construct(public int $eventId) {}
}
