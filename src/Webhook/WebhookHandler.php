<?php

namespace App\Webhook;

use App\Message\ProcessWebhook;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

#[AsMessageHandler]
final readonly class WebhookHandler
{
    public function __construct(private Connection $db, private PayloadCipher $cipher, private EventProjector $projector) {}

    public function __invoke(ProcessWebhook $message): void
    {
        $id = $message->eventId;
        $attempt = $this->begin($id);
        if ($attempt === null) {
            return;
        }
        $start = hrtime(true);
        try {
            $this->db->transactional(function () use ($id, $attempt, $start): void {
                $event = $this->db->fetchAssociative('SELECT * FROM webhook_event WHERE id = ? FOR UPDATE', [$id]);
                if (!$event || (int) $event['attempts'] !== $attempt || $event['status'] !== 'processing') {
                    return;
                }
                $payload = $this->cipher->decrypt($event['encrypted_payload']);
                $status = $this->projector->project($event, $payload) ? 'processed' : 'ignored';
                $this->finish($id, $attempt, $status, $status, $start);
            });
        } catch (\Throwable) {
            $this->db->transactional(fn () => $this->finish($id, $attempt, 'pending', 'failed', $start, 'Échec de traitement interne.'));
            throw new \RuntimeException('Échec de traitement de l’événement WhatsApp.');
        }
    }

    #[AsEventListener(priority: -110)]
    public function afterFailure(WorkerMessageFailedEvent $failure): void
    {
        $message = $failure->getEnvelope()->getMessage();
        if ($message instanceof ProcessWebhook && !$failure->willRetry()) {
            $this->db->update('webhook_event', [
                'status' => 'failed', 'processed_at' => gmdate('Y-m-d H:i:s'), 'error' => 'Tentatives de traitement épuisées.',
            ], ['id' => $message->eventId, 'status' => 'pending']);
        }
    }

    private function begin(int $id): ?int
    {
        return $this->db->transactional(function () use ($id): ?int {
            $row = $this->db->fetchAssociative('SELECT status, attempts FROM webhook_event WHERE id = ? FOR UPDATE', [$id]);
            if (!$row || !in_array($row['status'], ['pending', 'processing'], true)) {
                return null;
            }
            $attempt = (int) $row['attempts'] + 1;
            if ($row['status'] === 'processing') {
                $this->db->update('webhook_attempt', ['status' => 'failed', 'error' => 'Tentative interrompue.'],
                    ['event_id' => $id, 'attempt' => $row['attempts'], 'status' => 'processing']);
            }
            $this->db->update('webhook_event', ['status' => 'processing', 'attempts' => $attempt], ['id' => $id]);
            $this->db->insert('webhook_attempt', [
                'event_id' => $id, 'attempt' => $attempt, 'status' => 'processing', 'started_at' => gmdate('Y-m-d H:i:s'),
            ]);

            return $attempt;
        });
    }

    private function finish(int $id, int $attempt, string $state, string $result, int $start, ?string $error = null): void
    {
        $duration = (int) ((hrtime(true) - $start) / 1e6);
        $this->db->update('webhook_event', [
            'status' => $state, 'duration_ms' => $duration, 'error' => $error,
            'processed_at' => $state === 'pending' ? null : gmdate('Y-m-d H:i:s'),
        ], ['id' => $id, 'attempts' => $attempt, 'status' => 'processing']);
        $this->db->update('webhook_attempt', ['status' => $result, 'duration_ms' => $duration, 'error' => $error],
            ['event_id' => $id, 'attempt' => $attempt]);
    }
}

