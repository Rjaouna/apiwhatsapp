<?php

namespace App\WhatsApp;

use App\Repository\OperationsRepository;
use App\Webhook\PayloadCipher;
use Doctrine\DBAL\Connection;

final readonly class WhatsAppSettings
{
    public function __construct(
        private WhatsAppConfig $config,
        private WhatsAppClient $client,
        private PayloadCipher $cipher,
        private OperationsRepository $operations,
        private Connection $db,
        private string $publicUrl,
    ) {}

    public function summary(): array
    {
        $apiProblems = $this->config->apiProblems();
        $webhookProblems = $this->config->webhookProblems();
        if (!$this->cipher->isConfigured()) {
            $webhookProblems[] = 'Clé de chiffrement des événements manquante ou invalide';
        }
        $url = filter_var($this->publicUrl, FILTER_VALIDATE_URL) ?: null;
        if ($url !== null && (!in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null)) {
            $url = null;
        }
        if ($url === null || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $webhookProblems[] = 'URL publique HTTPS requise pour la réception des notifications Meta';
        }
        $lastTest = $this->operations->setting('meta.health');

        return [
            'version' => preg_match('/^v\d{1,3}\.\d{1,2}$/D', $this->config->version) ? $this->config->version : '',
            'phoneId' => ctype_digit($this->config->phoneId) ? $this->config->phoneId : '',
            'businessId' => ctype_digit($this->config->businessId) ? $this->config->businessId : '',
            'callback' => $url === null ? null : rtrim($url, '/').'/api/whatsapp/webhook',
            'problems' => [...$apiProblems, ...$webhookProblems],
            'apiProblems' => $apiProblems,
            'webhookProblems' => $webhookProblems,
            'lastTest' => $lastTest === null ? null : json_decode($lastTest, true, 16, JSON_THROW_ON_ERROR),
            'lastEvent' => $this->db->fetchOne('SELECT MAX(received_at) FROM webhook_event'),
            'errors' => $this->db->fetchAllAssociative(
                "SELECT endpoint, http_code, correlation, created_at FROM api_request_log WHERE status = 'error' ORDER BY created_at DESC, id DESC LIMIT 8",
            ),
        ];
    }

    public function test(int $actor): void
    {
        $result = ['ok' => false, 'date' => gmdate('Y-m-d H:i:s')];
        $this->operations->audit($actor, 'whatsapp.test_connection', 'settings');
        try {
            $problems = $this->config->apiProblems();
            if ($problems !== []) {
                $result['configurationIncomplete'] = true;
                throw new \DomainException('Aucune requête envoyée à Meta. Renseignez les paramètres indiqués dans Connexion Meta.');
            }
            $this->client->health();
            $result['ok'] = true;
        } catch (MetaException | \DomainException $error) {
            $result['error'] = $error->getMessage();
            throw $error;
        } finally {
            $this->operations->saveSetting('meta.health', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Dernier contrôle de connexion à Meta.');
        }
    }
}

