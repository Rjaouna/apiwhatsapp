<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'receipt_message', columns: ['wa_id','occurred_at'])]
#[ORM\Index(name: 'receipt_date', columns: ['occurred_at'])]
final class DeliveryReceipt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 255, options: ['collation' => 'utf8mb4_bin'])]
    public string $waId;

    #[ORM\Column(length: 64, unique: true)]
    public string $eventKey;

    #[ORM\Column(length: 20)]
    public string $status;

    #[ORM\Column()]
    public \DateTimeImmutable $occurredAt;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $errorCode = null;
}

