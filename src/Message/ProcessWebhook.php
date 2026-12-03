<?php

namespace App\Message;

final readonly class ProcessWebhook
{
    public function __construct(public int $eventId) {}
}

