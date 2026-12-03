<?php

namespace App\Webhook;

use App\Message\ProcessWebhook;
use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class WebhookInbox
{
    public function __construct(
        private Connection $db,
        private PayloadCipher $cipher,
        private MessageBusInterface $bus,
        private OperationsRepository $operations,
    ) {}

    public function receive(array $events): void
    {
        $correlation = bin2hex(random_bytes(16));
        $this->db->transactional(function () use ($events, $correlation): void {
            foreach ($events as $event) {
                $subject = $event->payload['message']['from'] ?? $event->payload['message']['from_user_id']
                    ?? $event->payload['status']['recipient_id'] ?? $event->payload['status']['recipient_user_id'] ?? null;
                try {
                    $this->db->insert('webhook_event', [
                        'event_type' => $event->type,
                        'direction' => $event->direction,
                        'external_id' => $event->externalId,
                        'subject_key' => is_string($subject) ? $this->cipher->subjectKey($subject) : null,
                        'idempotency_key' => $event->key,
                        'correlation' => $correlation,
                        'encrypted_payload' => $this->cipher->encrypt($event->payload),
                        'status' => 'pending',
                        'attempts' => 0,
                        'received_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
                $this->bus->dispatch(new ProcessWebhook((int) $this->db->lastInsertId()));
            }
        });
    }

    public function retry(int $id, int $actor): void
    {
        $this->db->transactional(function () use ($id, $actor): void {
            if (!$this->db->update('webhook_event', ['status' => 'pending', 'error' => null, 'processed_at' => null], ['id' => $id, 'status' => 'failed'])) {
                throw new ConflictHttpException('Cet événement ne peut pas être retraité.');
            }
            $this->db->delete('messenger_messages', ['queue_name' => 'failed', 'body' => (string) $id]);
            $this->bus->dispatch(new ProcessWebhook($id));
            $this->operations->audit($actor, 'webhook.retry', 'event:'.$id);
        });
    }
}

