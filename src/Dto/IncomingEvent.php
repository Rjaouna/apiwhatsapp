<?php

namespace App\Dto;

final readonly class IncomingEvent
{
    public function __construct(
        public string $type,
        public ?string $direction,
        public ?string $externalId,
        public string $key,
        public array $payload,
    ) {}
}

