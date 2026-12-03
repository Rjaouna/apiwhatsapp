<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class SendMessageInput
{
    /** @param list<string> $parameters */
    public function __construct(
        #[Assert\Uuid(versions: [4])] public string $key,
        #[Assert\Choice(choices: ['text', 'template', 'media'])] public string $type,
        #[Assert\Length(max: 4096)] public string $text,
        #[Assert\Regex('/^[a-z0-9_]{0,100}$/D')] public string $template,
        #[Assert\Regex('/^(?:[a-z]{2,3}(?:_[A-Z]{2})?)?$/D')] public string $language,
        #[Assert\Count(max: 30)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(min: 1, max: 1024)])]
        public array $parameters,
        public bool $optInConfirmed,
    ) {}
}

