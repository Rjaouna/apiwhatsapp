<?php

namespace App\Message;

final readonly class TranscribeVoice
{
    public function __construct(public int $eventId) {}
}
