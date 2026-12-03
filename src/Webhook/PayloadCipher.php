<?php

namespace App\Webhook;

final class PayloadCipher
{
    public function __construct(#[\SensitiveParameter] private readonly string $encodedKey) {}

    public function isConfigured(): bool
    {
        $key = base64_decode($this->encodedKey, true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
    }

    public function encrypt(#[\SensitiveParameter] array $payload): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return base64_encode($nonce.sodium_crypto_secretbox($json, $nonce, $this->key()));
    }

    public function subjectKey(string $identity): string
    {
        return hash_hmac('sha256', "subject\0".$identity, $this->key());
    }

    public function decrypt(#[\SensitiveParameter] string $packed): array
    {
        $bytes = base64_decode($packed, true);
        if (!is_string($bytes) || strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \RuntimeException('Payload illisible.');
        }

        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $decoded = sodium_crypto_secretbox_open(substr($bytes, strlen($nonce)), $nonce, $this->key());
        if ($decoded === false) {
            throw new \RuntimeException('Payload illisible.');
        }

        return json_decode($decoded, true, 64, JSON_THROW_ON_ERROR);
    }

    private function key(): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Clé de stockage webhook indisponible.');
        }

        return base64_decode($this->encodedKey, true);
    }
}

