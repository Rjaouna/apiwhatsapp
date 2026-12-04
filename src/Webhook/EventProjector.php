<?php

namespace App\Webhook;

use App\Assistant\AgentSettings;
use App\Message\ReplyWithAssistant;
use App\Message\TranscribeVoice;
use App\Repository\ConversationRepository;
use App\WhatsApp\DeliveryProjector;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class EventProjector
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private DeliveryProjector $deliveries,
        private AgentSettings $assistant,
        private MessageBusInterface $bus,
    ) {}

    public function project(array $event, array $payload): bool
    {
        $id = $event['external_id'];
        if ($id === null) {
            return false;
        }
        $received = $event['received_at'];
        if (isset($payload['status'])) {
            $status = $payload['status'];
            if (!in_array($status['status'] ?? null, ['sent', 'delivered', 'read', 'failed'], true)) {
                return false;
            }
            $opaque = $status['biz_opaque_callback_data'] ?? null;
            $requestKey = is_string($opaque) && preg_match('/^[a-f0-9-]{36}$/D', $opaque) ? $opaque : null;
            $code = $status['errors'][0]['code'] ?? null;
            $this->deliveries->accept($id, $requestKey, $event['idempotency_key'], $status['status'],
                $this->timestamp($status['timestamp'] ?? null, $received) ?? $received, is_int($code) ? (string) $code : null);

            return true;
        }

        $message = $payload['message'] ?? [];
        $from = $message['from'] ?? $message['from_user_id'] ?? null;
        if (!is_string($from) || !preg_match('/^[A-Za-z0-9._:-]{1,191}$/D', $from)) {
            return false;
        }
        $type = substr($event['event_type'], strlen('message.'));
        $occurredAt = $this->timestamp($message['timestamp'] ?? null, $received);
        $at = $occurredAt ?? $received;
        $name = $payload['contact']['profile']['name'] ?? null;
        $conversation = $this->conversations->open($from, is_string($name) ? mb_substr($name, 0, 190) : null, $received, $at);
        $media = $this->media($message[$type] ?? null, $type);
        $body = $this->body($type, $message);
        try {
            $this->db->insert('whats_app_message', [
                'wa_id' => $id, 'conversation_id' => $conversation, 'direction' => 'inbound',
                'type' => $type, 'body' => $body, 'media' => $media === null ? null : json_encode($media, JSON_THROW_ON_ERROR),
                'status' => 'received', 'received_at' => $received, 'created_at' => $at,
            ]);
        } catch (UniqueConstraintViolationException) {
            return true;
        }
        $inbound = (int) $this->db->lastInsertId();
        $this->conversations->touch($conversation, $inbound, $at, true, $occurredAt);
        if ($occurredAt !== null && in_array($type, ['text', 'audio'], true) && $this->assistant->enabledFor($received)) {
            if ($type === 'audio' && $media !== null) {
                $this->bus->dispatch(new TranscribeVoice((int) $event['id']));
            } elseif ($type === 'text' && $this->conversations->canAutoReply($conversation, $inbound)) {
                $this->bus->dispatch(new ReplyWithAssistant((int) $event['id']));
            }
        }

        return true;
    }

    private function timestamp(mixed $value, string $received): ?string
    {
        $seconds = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($seconds === false || $seconds > strtotime($received.' UTC') + 300) {
            return null;
        }

        return min(gmdate('Y-m-d H:i:s', $seconds), $received);
    }

    private function media(mixed $data, string $type): ?array
    {
        if (!in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)
            || !is_array($data) || !is_string($data['id'] ?? null) || !ctype_digit($data['id'])) {
            return null;
        }

        return [
            'id' => $data['id'],
            'filename' => is_string($data['filename'] ?? null) ? mb_substr($data['filename'], 0, 190) : null,
        ];
    }

    private function body(string $type, array $message): ?string
    {
        $value = match ($type) {
            'text' => $message['text']['body'] ?? null,
            'audio' => null,
            'interactive' => $message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? null,
            'button' => $message['button']['text'] ?? null,
            'reaction' => $message['reaction']['emoji'] ?? null,
            'contacts' => implode(', ', array_filter(array_map(
                static fn ($contact) => is_string($contact['name']['formatted_name'] ?? null) ? $contact['name']['formatted_name'] : null,
                is_array($message['contacts'] ?? null) ? $message['contacts'] : [],
            ))),
            'location' => $this->location($message['location'] ?? []),
            default => $message[$type]['caption'] ?? null,
        };

        return is_string($value) ? mb_substr($value, 0, 4096) : null;
    }

    private function location(mixed $data): ?string
    {
        if (!is_array($data) || !is_numeric($data['latitude'] ?? null) || !is_numeric($data['longitude'] ?? null)) {
            return null;
        }

        return sprintf('%s, %s', $data['latitude'], $data['longitude']);
    }
}

