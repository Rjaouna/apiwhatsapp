<?php

namespace App\Assistant;

final class OpenAiException extends \DomainException
{
    public function __construct(
        string $message,
        public readonly string $diagnostic,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}
