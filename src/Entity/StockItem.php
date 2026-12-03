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

    #[ORM\Column(length: 255)]
    public string $label;

    #[ORM\Column]
    public int $priceMinor;

    #[ORM\Column(length: 3)]
    public string $currency;

    #[ORM\Column]
    public int $quantity;
}
