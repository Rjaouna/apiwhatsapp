<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'contact_activity', columns: ['last_activity'])]
#[ORM\Index(name: 'contact_created', columns: ['created_at'])]
final class WhatsAppContact
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 191, unique: true, options: ['collation' => 'utf8mb4_bin'])]
    public string $waId;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(length: 190, nullable: true)]
    public ?string $name = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastActivity = null;

    #[ORM\Column()]
    public \DateTimeImmutable $createdAt;
}

