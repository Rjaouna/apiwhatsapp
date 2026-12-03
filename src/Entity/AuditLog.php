<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'audit_date', columns: ['created_at'])]
final class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $actor = null;

    #[ORM\Column(length: 64)]
    public string $action;

    #[ORM\Column(length: 100)]
    public string $resource;

    #[ORM\Column(nullable: true)]
    public ?array $metadata = null;

    #[ORM\Column()]
    public \DateTimeImmutable $createdAt;
}

