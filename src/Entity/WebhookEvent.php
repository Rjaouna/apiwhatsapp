<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'event_date', columns: ['received_at','id'])]
#[ORM\Index(name: 'event_status', columns: ['status','received_at'])]
#[ORM\Index(name: 'event_type', columns: ['event_type','received_at'])]
#[ORM\Index(name: 'event_external', columns: ['external_id'])]
#[ORM\Index(name: 'event_subject', columns: ['subject_key'])]
final class WebhookEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 100)]
    public string $eventType;

    #[ORM\Column(length: 12, nullable: true)]
    public ?string $direction = null;

    #[ORM\Column(length: 255, nullable: true, options: ['collation' => 'utf8mb4_bin'])]
    public ?string $externalId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $subjectKey = null;

    #[ORM\Column(length: 64, unique: true)]
    public string $idempotencyKey;

    #[ORM\Column(length: 32)]
    public string $correlation;

    #[ORM\Column(type: 'text', length: 16777215)]
    public string $encryptedPayload;

    #[ORM\Column(length: 16)]
    public string $status;

    #[ORM\Column()]
    public int $attempts = 0;

    #[ORM\Column()]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(nullable: true)]
    public ?int $durationMs = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $error = null;
}

