<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'event_attempt', columns: ['event_id','attempt'])]
final class WebhookAttempt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public WebhookEvent $event;

    #[ORM\Column()]
    public int $attempt;

    #[ORM\Column(length: 16)]
    public string $status;

    #[ORM\Column()]
    public \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    public ?int $durationMs = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $error = null;
}

