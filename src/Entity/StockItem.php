<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
final class StockItem
{
    #[ORM\Id]
    #[ORM\Column(length: 100)]
    public string $reference;

    #[ORM\Id]
    #[ORM\Column(length: 100)]
    public string $brand;

    #[ORM\Column(type: 'text', length: 65535)]
    public string $label;

    #[ORM\Column]
    public int $priceMinor;

    #[ORM\Column(length: 3)]
    public string $currency;

    #[ORM\Column]
    public int $quantity;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $crossReference = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $oem = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $webCode = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $vehicle = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $vehicleYears = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $family = null;
}
