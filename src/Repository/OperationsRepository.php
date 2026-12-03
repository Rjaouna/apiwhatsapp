<?php

namespace App\Repository;

use Doctrine\DBAL\Connection;

final readonly class OperationsRepository
{
    public function __construct(private Connection $db) {}

    public function audit(?int $actor, string $action, string $resource, array $metadata = []): void
    {
        $this->db->insert('audit_log', [
            'actor_id' => $actor, 'action' => $action, 'resource' => $resource,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function setting(string $key, bool $lock = false): ?string
    {
        $value = $this->db->fetchOne('SELECT setting_value FROM application_setting WHERE setting_key = ?'.($lock ? ' FOR UPDATE' : ''), [$key]);

        return $value === false ? null : $value;
    }

    public function saveSetting(string $key, string $value, string $description): void
    {
        $this->db->executeStatement(
            'INSERT INTO application_setting (setting_key, setting_value, description, updated_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
            [$key, $value, $description, gmdate('Y-m-d H:i:s')],
        );
    }

    public function apiLog(string $method, string $endpoint, int $code, int $ms, string $correlation, ?string $metaCode): void
    {
        $this->db->insert('api_request_log', [
            'method' => $method, 'endpoint' => $endpoint, 'http_code' => $code, 'duration_ms' => $ms,
            'status' => $code >= 200 && $code < 300 && $metaCode === null ? 'success' : 'error',
            'correlation' => $correlation, 'technical' => json_encode(['code' => $metaCode], JSON_THROW_ON_ERROR),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}

