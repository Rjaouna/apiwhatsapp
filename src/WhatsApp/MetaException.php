<?php

namespace App\WhatsApp;

final class MetaException extends \RuntimeException
{
    public function __construct(
        public readonly ?int $httpCode,
        public readonly ?string $metaCode,
        public readonly string $correlation,
        public readonly bool $uncertain,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct(match ($httpCode) {
            401, 403 => 'Accès Meta refusé. Vérifiez le jeton et ses permissions.',
            429 => 'Limite Meta atteinte. Attendez avant une nouvelle action.',
            null => 'Meta n’a pas confirmé le résultat de la requête.',
            default => $uncertain ? 'Meta n’a pas confirmé le résultat de la requête.' : 'Meta a refusé la requête.',
        });
    }
}

