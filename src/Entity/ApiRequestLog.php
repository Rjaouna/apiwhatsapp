<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'api_date', columns: ['created_at'])]
#[ORM\Index(name: 'api_status', columns: ['status','created_at'])]
final class ApiRequestLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 8)]
    public string $method;

    #[ORM\Column(length: 64)]
    public string $endpoint;

    #[ORM\Column()]
    public int $httpCode;

    #[ORM\Column()]
    public int $durationMs;

    #[ORM\Column(length: 16)]
    public string $status;

    #[ORM\Column(length: 32)]
    public string $correlation;

    #[ORM\Column(nullable: true)]
    public ?array $technical = null;

    #[ORM\Column()]
    public \DateTimeImmutable $createdAt;
}

