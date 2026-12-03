<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
final class ApplicationSetting
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    public string $settingKey;

    #[ORM\Column(type: 'text', length: 65535)]
    public string $settingValue;

    #[ORM\Column(length: 255)]
    public string $description;

    #[ORM\Column()]
    public \DateTimeImmutable $updatedAt;
}

