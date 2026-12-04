<?php

namespace App\Assistant;

use App\Message\ReplyWithAssistant;
use App\Message\TranscribeVoice;
use App\Repository\ConversationRepository;
use App\WhatsApp\MetaException;
use App\WhatsApp\WhatsAppClient;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class VoiceTranscriptionHandler
{
    public function __construct(
        private Connection $db,
        private AgentSettings $settings,
        private ConversationRepository $conversations,
        private WhatsAppClient $whatsApp,
        private OpenAiClient $openAi,
        private MessageBusInterface $bus,
    ) {}

    public function __invoke(TranscribeVoice $job): void
    {
        $voice = $this->pendingVoice($job->eventId);
        if (!$voice || !$this->settings->enabledFor($voice['received_at'])) {
            return;
        }

        $file = tmpfile();
        if ($file === false) {
            throw new \RuntimeException('Impossible d’ouvrir un fichier temporaire pour le vocal.');
        }
        try {
            $media = json_decode($voice['media'], true, 16, JSON_THROW_ON_ERROR);
            $mime = $this->whatsApp->download($media['id'], $file);
            if (!$this->settings->enabledFor($voice['received_at']) || !$this->pendingVoice($job->eventId)) {
                return;
            }
            $transcript = $this->openAi->transcribe($this->settings->configuration()['key'], $file, $mime);
        } catch (MetaException $error) {
            if ($error->httpCode === null || $error->httpCode >= 500 || in_array($error->httpCode, [408, 429], true)) {
                throw $error;
            }
            throw new UnrecoverableMessageHandlingException($error->getMessage().' Référence '.$error->correlation);
        } catch (\DomainException $error) {
            if ($error instanceof OpenAiException && $error->retryable) {
                throw $error;
            }
            throw new UnrecoverableMessageHandlingException($error->getMessage());
        } finally {
            fclose($file);
        }

        $this->db->transactional(function () use ($job, $voice, $transcript): void {
            $conversation = (int) $voice['conversation_id'];
            $inbound = (int) $voice['id'];
            $this->db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$conversation]);
            if (!$this->pendingVoice($job->eventId) || !$this->settings->enabledFor($voice['received_at'])) {
                return;
            }
            $this->db->update('whats_app_message', ['body' => $transcript, 'error_code' => null], ['id' => $inbound]);
            if ($this->conversations->canAutoReply($conversation, $inbound)) {
                $this->bus->dispatch(new ReplyWithAssistant($job->eventId));
            }
        });
    }

    private function pendingVoice(int $event): array|false
    {
        return $this->db->fetchAssociative(
            "SELECT m.id, m.conversation_id, m.media, e.received_at FROM webhook_event e
             JOIN whats_app_message m ON m.wa_id = e.external_id AND m.direction = 'inbound' AND m.type = 'audio'
             JOIN conversation c ON c.id = m.conversation_id
             WHERE e.id = ? AND e.event_type = 'message.audio' AND e.status = 'processed'
             AND m.body IS NULL AND m.media IS NOT NULL AND m.created_at > ?
             AND c.status = 'active' AND c.mode <> 'human'
             AND NOT EXISTS (SELECT 1 FROM whats_app_message later WHERE later.conversation_id = c.id
                 AND later.id > m.id AND later.direction = 'outbound' AND later.status <> 'failed')",
            [$event, gmdate('Y-m-d H:i:s', time() - 86400)],
        );
    }

    #[AsEventListener(priority: -110)]
    public function afterFailure(WorkerMessageFailedEvent $failure): void
    {
        $job = $failure->getEnvelope()->getMessage();
        if ($job instanceof TranscribeVoice && !$failure->willRetry()) {
            $this->db->executeStatement(
                "UPDATE whats_app_message m JOIN webhook_event e ON e.external_id = m.wa_id
                 SET m.error_code = 'transcription_failed'
                 WHERE e.id = ? AND m.direction = 'inbound' AND m.type = 'audio' AND m.body IS NULL",
                [$job->eventId],
            );
        }
    }
}
