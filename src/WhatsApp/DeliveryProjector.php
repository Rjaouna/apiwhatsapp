<?php

namespace App\WhatsApp;

use Doctrine\DBAL\Connection;

final readonly class DeliveryProjector
{
    private const array PRECEDENCE = ['queued' => 0, 'sending' => 0, 'uncertain' => 0, 'sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];

    public function __construct(private Connection $db) {}

    public function accept(string $waId, ?string $requestKey, string $key, string $status, string $at, ?string $code): void
    {
        $this->db->executeStatement(
            'INSERT INTO delivery_receipt (wa_id, event_key, status, occurred_at, error_code) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE event_key = event_key',
            [$waId, $key, $status, $at, $code],
        );
        $message = $this->db->fetchAssociative(
            "SELECT id, wa_id FROM whats_app_message WHERE wa_id = ? AND direction = 'outbound' FOR UPDATE", [$waId],
        );
        if (!$message && $requestKey !== null) {
            $message = $this->db->fetchAssociative(
                "SELECT id, wa_id FROM whats_app_message WHERE request_key = ? AND direction = 'outbound' FOR UPDATE", [$requestKey],
            );
            if ($message && $message['wa_id'] === null) {
                $this->db->update('whats_app_message', ['wa_id' => $waId], ['id' => $message['id']]);
                $message['wa_id'] = $waId;
            }
        }
        if ($message && $message['wa_id'] === $waId) {
            $this->apply((int) $message['id'], $waId);
        }
    }

    public function apply(int $id, string $waId): void
    {
        $row = $this->db->fetchAssociative('SELECT * FROM whats_app_message WHERE id = ? FOR UPDATE', [$id]);
        if (!$row) {
            return;
        }
        $patch = [];
        $state = $row['status'];
        foreach ($this->db->fetchAllAssociative(
            'SELECT status, occurred_at, error_code FROM delivery_receipt WHERE wa_id = ? ORDER BY occurred_at, id FOR UPDATE', [$waId],
        ) as $receipt) {
            $next = $receipt['status'];
            if (self::PRECEDENCE[$next] >= (self::PRECEDENCE[$state] ?? 0)) {
                $state = $next;
                $patch['status'] = $next;
                $patch['error_code'] = $next === 'failed' ? $receipt['error_code'] : null;
            }
            $column = match ($next) {
                'sent' => 'sent_at',
                'delivered' => 'delivered_at',
                'read' => 'read_at',
                default => null,
            };
            if ($column !== null) {
                $prior = $patch[$column] ?? $row[$column];
                $patch[$column] = $prior === null ? $receipt['occurred_at'] : min($prior, $receipt['occurred_at']);
            }
        }
        if ($patch !== []) {
            $this->db->update('whats_app_message', $patch, ['id' => $id]);
        }
    }
}

