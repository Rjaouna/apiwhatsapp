<?php

namespace App\Integration;

interface StockSynchronizer
{
    public function synchronize(): void;
}

