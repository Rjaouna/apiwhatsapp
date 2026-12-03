<?php

namespace App\Assistant;

use App\Repository\OperationsRepository;
use App\Webhook\PayloadCipher;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AgentSettings
{
    private const KEY = 'assistant.config';

    public function __construct(
        private Connection $db,
        private OperationsRepository $operations,
        #[Autowire(service: 'app.agent_cipher')] private PayloadCipher $cipher,
    ) {}

    public function status(): array
    {
        $config = $this->stored();

        return [
            'model' => $config['model'],
            'instructions' => $config['instructions'],
            'enabled' => $config['enabled'] && $this->cipher->isConfigured() && $config['encryptedKey'] !== '',
            'hasKey' => $config['encryptedKey'] !== '',
            'storageReady' => $this->cipher->isConfigured(),
        ];
    }

    public function enabledFor(string $receivedAt): bool
    {
        $config = $this->stored();

        return $config['enabled'] && $config['encryptedKey'] !== '' && $this->cipher->isConfigured()
            && $receivedAt >= $config['enabledSince'];
    }

    public function configuration(): array
    {
        $config = $this->stored();
        if ($config['encryptedKey'] === '' || !$this->cipher->isConfigured()) {
            throw new \DomainException('Configurez la clé de stockage et la clé API OpenAI.');
        }
        try {
            $key = $this->cipher->decrypt($config['encryptedKey'])['key'];
        } catch (\RuntimeException|\JsonException) {
            throw new \DomainException('La clé API OpenAI enregistrée ne peut pas être lue. Enregistrez-la de nouveau.');
        }

        return ['key' => $key, 'model' => $config['model'], 'instructions' => $config['instructions']];
    }

    public function save(int $actor, string $model, string $instructions, #[\SensitiveParameter] string $key, bool $enabled): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$/D', $model)) {
            throw new \DomainException('Indiquez un identifiant de modèle OpenAI valide.');
        }
        if ($key !== '' && !preg_match('/^[!-~]{16,512}$/D', $key)) {
            throw new \DomainException('La clé API OpenAI est invalide.');
        }
        if (($enabled || $key !== '') && !$this->cipher->isConfigured()) {
            throw new \DomainException('Renseignez AGENT_CONFIG_KEY dans le .env.local du serveur.');
        }
        $this->db->transactional(function () use ($actor, $model, $instructions, $key, $enabled): void {
            $current = $this->stored(lock: true);
            $encryptedKey = $key !== '' ? $this->cipher->encrypt(['key' => $key]) : $current['encryptedKey'];
            if ($enabled && $encryptedKey === '') {
                throw new \DomainException('Enregistrez une clé API OpenAI avant d’activer l’agent.');
            }
            if ($enabled && $key === '') {
                $this->configuration();
            }
            $enabledSince = $enabled ? ($current['enabled'] ? $current['enabledSince'] : gmdate('Y-m-d H:i:s')) : '';
            $this->operations->saveSetting(self::KEY, json_encode(compact('model', 'instructions', 'enabled', 'encryptedKey', 'enabledSince'), JSON_THROW_ON_ERROR),
                'Configuration de l’agent IA');
            $this->operations->audit($actor, 'assistant.configure', 'assistant', ['enabled' => $enabled, 'model' => $model, 'key_changed' => $key !== '']);
        });
    }

    private function stored(bool $lock = false): array
    {
        $value = $this->operations->setting(self::KEY, $lock);
        $defaults = ['model' => 'gpt-4.1-mini', 'instructions' => '', 'enabled' => false, 'enabledSince' => '', 'encryptedKey' => ''];

        return $value === null ? $defaults : json_decode($value, true, 16, JSON_THROW_ON_ERROR) + $defaults;
    }
}
