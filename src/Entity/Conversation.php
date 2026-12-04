<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'conversation_activity', columns: ['last_message_at'])]
#[ORM\Index(name: 'conversation_status', columns: ['status','last_message_at'])]
final class Conversation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public WhatsAppContact $contact;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $assignee = null;

    #[ORM\Column(length: 16)]
    public string $status = 'active';

    #[ORM\Column(length: 16)]
    public string $mode = 'manual';

    #[ORM\Column(nullable: true)]
    public ?array $orderQuestionnaire = null;

    #[ORM\Column()]
    public int $unread = 0;

    #[ORM\Column(nullable: true)]
    public ?int $lastMessage = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastMessageAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastInboundAt = null;

    #[ORM\Column()]
    public \DateTimeImmutable $createdAt;
}

