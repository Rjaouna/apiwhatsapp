<?php

namespace App\Integration;

interface StockCatalog
{
    /** @return iterable<array{reference: string, brand: string, label: string, priceMinor: int, currency: string, quantity: int, crossReference: ?string, oem: ?string, webCode: ?string, vehicle: ?string, vehicleYears: ?string, family: ?string, relevance: int}> */
    public function search(string $query): iterable;

    public function lastSuccessfulSync(): ?\DateTimeImmutable;
}

