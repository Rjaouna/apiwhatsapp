<?php

namespace App\Assistant;

final class OpenAiException extends \DomainException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
