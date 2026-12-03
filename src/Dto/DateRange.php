<?php

namespace App\Dto;

final readonly class DateRange
{
    public function __construct(public \DateTimeImmutable $start, public \DateTimeImmutable $end) {}

    public function fromUtc(): string { return gmdate('Y-m-d H:i:s', $this->start->getTimestamp()); }
    public function toUtc(): string { return gmdate('Y-m-d H:i:s', $this->end->getTimestamp()); }

    public function bounds(): array { return [$this->fromUtc(), $this->toUtc()]; }
}

