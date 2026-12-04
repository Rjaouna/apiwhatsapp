<?php

namespace App\Assistant;

use App\Dto\SendMessageInput;
use App\Integration\ConversationAssistant;
use App\Message\ReplyWithAssistant;
use App\Messaging\OutgoingMessages;
use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use App\WhatsApp\MetaException;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class ReplyHandler
{
    public function __construct(
        private Connection $db,
        private AgentSettings $settings,
        private ConversationRepository $conversations,
        private ConversationAssistant $assistant,
        private OutgoingMessages $outgoing,
        private OperationsRepository $operations,
        private OrderHandoff $orders,
    ) {}

    public function __invoke(ReplyWithAssistant $job): void
    {
        $message = $this->db->fetchAssociative(
            "SELECT m.id, m.conversation_id, m.order_alert_status, m.order_acknowledgment, e.received_at FROM webhook_event e
             JOIN whats_app_message m ON m.wa_id = e.external_id AND m.direction = 'inbound'
             WHERE e.id = ? AND e.event_type IN ('message.text', 'message.audio') AND e.status = 'processed'", [$job->eventId],
        );
        if (!$message || !$this->settings->enabledFor($message['received_at'])) {
            return;
        }
        $conversation = (int) $message['conversation_id'];
        $inbound = (int) $message['id'];
        $hash = hash('sha256', 'hopic-assistant:'.$inbound);
        $key = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
        if ($this->db->fetchOne('SELECT id FROM whats_app_message WHERE request_key = ?', [$key])) {
            return;
        }
        if ($message['order_alert_status'] !== null) {
            if ($message['order_alert_status'] === 'sent' && $message['order_acknowledgment'] !== null) {
                $this->sendReply($conversation, $inbound, $key, $message['order_acknowledgment'], orderAcknowledgment: true);
            }
            return;
        }
        if (!$this->conversations->canAutoReply($conversation, $inbound)) {
            return;
        }

        try {
            $answer = $this->assistant->propose($conversation);
        } catch (\DomainException $error) {
            if ($error instanceof OpenAiException && $error->retryable) {
                throw $error;
            }
            throw new UnrecoverableMessageHandlingException($error->getMessage());
        }
        if (!$this->settings->enabledFor($message['received_at'])) {
            return;
        }
        if ($answer['order'] !== null) {
            $confirmation = $this->orders->notify($conversation, $inbound, $answer['order'], $answer['draft']);
            if ($confirmation !== null && $this->settings->enabledFor($message['received_at'])) {
                $this->sendReply($conversation, $inbound, $key, $confirmation, orderAcknowledgment: true);
            }
            return;
        }
        if ($answer['handoff']) {
            $this->db->transactional(function () use ($conversation, $inbound): void {
                $this->db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$conversation]);
                if ($this->conversations->canAutoReply($conversation, $inbound)) {
                    $this->db->update('conversation', ['mode' => 'human'], ['id' => $conversation]);
                    $this->operations->audit(null, 'assistant.handoff', 'conversation:'.$conversation);
                }
            });

            return;
        }
        if ($answer['draft'] !== null) {
            $this->sendReply($conversation, $inbound, $key, $answer['draft']);
        }
    }

    private function sendReply(int $conversation, int $inbound, string $key, string $text, bool $orderAcknowledgment = false): void
    {
        try {
            $this->outgoing->send($conversation, null, new SendMessageInput($key, 'text', $text, '', '', [], false),
                replyTo: $inbound, orderAcknowledgment: $orderAcknowledgment);
        } catch (\DomainException) {
            // A collaborator or a newer message can take priority while the model responds.
        } catch (MetaException $error) {
            throw new UnrecoverableMessageHandlingException($error->getMessage().' Référence '.$error->correlation);
        }
    }
}
