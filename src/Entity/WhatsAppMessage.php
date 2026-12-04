<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'message_history', columns: ['conversation_id','id'])]
#[ORM\Index(name: 'message_date', columns: ['created_at','direction'])]
#[ORM\Index(name: 'message_chat_date', columns: ['conversation_id','direction','created_at'])]
final class WhatsAppMessage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Conversation $conversation;

    #[ORM\Column(length: 255, unique: true, nullable: true, options: ['collation' => 'utf8mb4_bin'])]
    public ?string $waId = null;

    #[ORM\Column(length: 36, unique: true, nullable: true)]
    public ?string $requestKey = null;

    #[ORM\Column(length: 12)]
    public string $direction;

    #[ORM\Column(length: 48)]
    public string $type;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $body = null;

    #[ORM\Column(nullable: true)]
    public ?array $media = null;

    #[ORM\Column(length: 20)]
    public string $status;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $receivedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $readAt = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $errorCode = null;

    #[ORM\Column(length: 16, nullable: true)]
    public ?string $orderAlertStatus = null;

    #[ORM\Column(type: 'text', length: 65535, nullable: true)]
    public ?string $orderAcknowledgment = null;

    #[ORM\Column()]
    public \DateTimeImmutable $createdAt;
}

