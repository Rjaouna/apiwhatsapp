<?php

namespace App\Assistant;

use App\Repository\OperationsRepository;
use App\Webhook\PayloadCipher;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AgentSettings
{
    private const KEY = 'assistant.config';
    private const DEFAULT_MODEL = 'gpt-4.1-mini';
    private const MODELS = [
        'gpt-4.1-mini' => 'GPT-4.1 mini',
        'gpt-5.4-mini' => 'GPT-5.4 mini',
        'gpt-6-luna' => 'GPT-6 Luna',
    ];

    public function __construct(
        private Connection $db,
        private OperationsRepository $operations,
        #[Autowire(service: 'app.agent_cipher')] private PayloadCipher $cipher,
        private OrderAlertSettings $orderAlerts,
    ) {}

    public function status(): array
    {
        $config = $this->stored();
        $hasKey = $config['encryptedKey'] !== '';
        $storageReady = $this->cipher->isConfigured();
        $keyPreview = null;
        if ($hasKey && $storageReady) {
            try {
                $key = $this->accessKey($config);
                $keyPreview = strlen($key) >= 16 ? substr($key, 0, 7).'••••••'.substr($key, -4) : '••••••••';
            } catch (\DomainException) {
                // A stored key can become unreadable if the storage key was changed.
            }
        }
        $keyReady = $keyPreview !== null;
        $lastTest = $keyReady ? $config['lastTest'] : null;
        $keyState = match (true) {
            !$hasKey => 'missing',
            !$storageReady => 'storage_missing',
            !$keyReady => 'unreadable',
            default => $lastTest['keyState'] ?? 'unverified',
        };
        $models = self::MODELS + [$config['model'] => $config['model'].' (modèle enregistré)'];

        return [
            'model' => $config['model'],
            'models' => $models,
            'companyDescription' => $config['companyDescription'],
            'instructions' => $config['instructions'],
            'enabled' => $config['enabled'] && $keyReady,
            'hasKey' => $hasKey,
            'keyReady' => $keyReady,
            'keyPreview' => $keyPreview,
            'keyState' => $keyState,
            'storageReady' => $storageReady,
            'lastTest' => $lastTest,
            'orderAlerts' => $config['orderAlerts'] + ['mailConfigured' => $this->orderAlerts->mailConfigured()],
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

        return [
            'key' => $this->accessKey($config),
            'model' => $config['model'],
            'companyDescription' => $config['companyDescription'],
            'instructions' => $config['instructions'],
            'revision' => $this->credentialsRevision($config),
            'orderAlerts' => $config['orderAlerts'],
        ];
    }

    public function recordTest(string $revision, bool $successful, string $keyState, string $message, ?string $diagnostic, ?int $httpStatus): bool
    {
        return $this->db->transactional(function () use ($revision, $successful, $keyState, $message, $diagnostic, $httpStatus): bool {
            $config = $this->stored(lock: true);
            if ($revision !== $this->credentialsRevision($config)) {
                return false;
            }
            $config['lastTest'] = ['at' => gmdate('Y-m-d H:i:s')] + compact('successful', 'keyState', 'message', 'diagnostic', 'httpStatus');
            $this->persist($config);

            return true;
        });
    }

    private function accessKey(#[\SensitiveParameter] array $config): string
    {
        if ($config['encryptedKey'] === '' || !$this->cipher->isConfigured()) {
            throw new \DomainException('Configurez la clé de stockage et la clé API OpenAI.');
        }
        try {
            $key = $this->cipher->decrypt($config['encryptedKey'])['key'] ?? null;
        } catch (\RuntimeException|\JsonException) {
            $key = null;
        }
        if (!is_string($key) || $key === '') {
            throw new \DomainException('La clé API OpenAI enregistrée ne peut pas être lue. Enregistrez-la de nouveau.');
        }

        return $key;
    }

    public function orderAlertConfiguration(): array
    {
        return $this->stored()['orderAlerts'];
    }

    public function save(int $actor, string $model, string $instructions, #[\SensitiveParameter] string $key, bool $enabled,
        ?string $companyDescription = null, ?array $orderAlerts = null): void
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
        $this->db->transactional(function () use ($actor, $model, $instructions, $key, $enabled, $companyDescription, $orderAlerts): void {
            $current = $this->stored(lock: true);
            $companyDescription ??= $current['companyDescription'];
            $orderAlerts = ($orderAlerts ?? []) + $current['orderAlerts'];
            $encryptedKey = $key !== '' ? $this->cipher->encrypt(['key' => $key]) : $current['encryptedKey'];
            if ($enabled && $encryptedKey === '') {
                throw new \DomainException('Enregistrez une clé API OpenAI avant d’activer l’agent.');
            }
            if ($enabled && $key === '') {
                $this->accessKey($current);
            }
            $enabledSince = $enabled ? ($current['enabled'] ? $current['enabledSince'] : gmdate('Y-m-d H:i:s')) : '';
            $lastTest = $key !== '' || $model !== $current['model'] ? null : $current['lastTest'];
            $this->persist(compact('model', 'companyDescription', 'instructions', 'enabled', 'encryptedKey', 'enabledSince', 'lastTest', 'orderAlerts'));
            $this->operations->audit($actor, 'assistant.configure', 'assistant', ['enabled' => $enabled, 'model' => $model, 'key_changed' => $key !== '']);
        });
    }

    private function stored(bool $lock = false): array
    {
        $value = $this->operations->setting(self::KEY, $lock);
        $defaults = ['model' => self::DEFAULT_MODEL, 'companyDescription' => '', 'instructions' => '', 'enabled' => false,
            'enabledSince' => '', 'encryptedKey' => '', 'lastTest' => null, 'orderAlerts' => OrderAlertSettings::DEFAULTS];

        $config = $value === null ? $defaults : json_decode($value, true, 16, JSON_THROW_ON_ERROR) + $defaults;
        $config['orderAlerts'] += OrderAlertSettings::DEFAULTS;

        return $config;
    }

    private function persist(#[\SensitiveParameter] array $config): void
    {
        $this->operations->saveSetting(self::KEY, json_encode($config, JSON_THROW_ON_ERROR), 'Configuration de l’agent IA');
    }

    private function credentialsRevision(#[\SensitiveParameter] array $config): string
    {
        return hash('sha256', $config['encryptedKey']."\0".$config['model']);
    }
}
