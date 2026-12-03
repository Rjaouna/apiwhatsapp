<?php

namespace App\Tests;

use Symfony\Component\HttpClient\Response\MockResponse;

final class NoExternalRequests
{
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        throw new \LogicException('Tout appel HTTP externe doit être simulé dans les tests.');
    }
}

