<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UserInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)] public string $name,
        #[Assert\Email]
        #[Assert\NotBlank]
        #[Assert\Length(max: 190)] public string $email,
        #[Assert\Choice(choices: ['ROLE_AGENT', 'ROLE_ADMIN'])] public string $role,
        #[\SensitiveParameter] #[Assert\Length(min: 14, max: 128)] public ?string $password,
        public bool $active = true,
    ) {}
}

