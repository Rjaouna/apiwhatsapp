<?php

namespace App\Messaging;

use App\Dto\SendMessageInput;
use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use App\WhatsApp\DeliveryProjector;
use App\WhatsApp\MediaPolicy;
use App\WhatsApp\MetaException;
use App\WhatsApp\WhatsAppClient;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class OutgoingMessages
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private OperationsRepository $operations,
        private WhatsAppClient $client,
        private DeliveryProjector $deliveries,
    ) {}

    public function send(int $conversation, ?int $actor, SendMessageInput $input, ?UploadedFile $upload = null, ?int $replyTo = null,
        bool $orderAcknowledgment = false, ?\Closure $onReserve = null): array
    {
        if ($replay = $this->existing($conversation, $input->key)) {
            return $replay;
        }
        $chat = $this->conversations->get($conversation);
        $recipient = $chat['phone'] ?? $chat['wa_id'];
        if (!is_string($recipient) || !preg_match('/^[A-Za-z0-9._:-]{1,191}$/D', $recipient)) {
            throw new \DomainException('Ce contact ne dispose pas d’une adresse WhatsApp valide.');
        }
        $this->assertWindow($chat, $input->type);
        $requiresConsent = $input->type === 'template' && !$this->isWindowOpen($chat);
        if ($requiresConsent && !$input->optInConfirmed) {
            throw new \DomainException('Confirmez l’accord du destinataire avant d’envoyer un modèle hors de la fenêtre de service.');
        }
        $media = null;
        switch ($input->type) {
            case 'text':
                if ($input->text === '') {
                    throw new \DomainException('Saisissez un message.');
                }
                $payload = ['type' => 'text', 'text' => ['body' => $input->text]];
                $body = $input->text;
                break;
            case 'template':
                $payload = $this->client->template($input->template, $input->language, $input->parameters);
                $body = $input->template.' · '.$input->language;
                break;
            case 'media':
                $media = $this->validateMedia($upload, $input->text);
                $payload = [];
                $body = $input->text !== '' ? $input->text : null;
                break;
            default:
                throw new \DomainException('Type de message invalide.');
        }

        // Reserve an immutable operation before starting any request that can send a message.
        $at = gmdate('Y-m-d H:i:s');
        try {
            $id = $this->db->transactional(function () use ($conversation, $actor, $input, $body, $media, $at, $requiresConsent, $replyTo, $orderAcknowledgment, $onReserve): int {
                if (!$this->db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$conversation])) {
                    throw new NotFoundHttpException('Conversation introuvable.');
                }
                if ($replyTo !== null) {
                    $eligible = $orderAcknowledgment
                        ? $this->conversations->canSendOrderAcknowledgment($conversation, $replyTo)
                        : $this->conversations->canAutoReply($conversation, $replyTo);
                    if (!$eligible) {
                        throw new \DomainException('La conversation ne permet plus cette réponse automatique.');
                    }
                }
                $this->db->insert('whats_app_message', [
                    'conversation_id' => $conversation, 'request_key' => $input->key, 'direction' => 'outbound',
                    'type' => $media['type'] ?? $input->type, 'body' => $body, 'status' => 'sending', 'created_at' => $at,
                ]);
                $id = (int) $this->db->lastInsertId();
                $onReserve?->__invoke($id);
                $this->conversations->touch($conversation, $id, $at, false);
                $this->operations->audit($actor, $replyTo === null ? 'message.send' : 'assistant.send', 'message:'.$id,
                    ['opt_in_confirmed' => $requiresConsent && $input->optInConfirmed]);

                return $id;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existing($conversation, $input->key) ?? throw $exception;
        }

        $startedSend = false;
        try {
            if ($media !== null) {
                $mediaId = $this->client->upload($upload->getPathname(), $media['filename'], $media['mime']);
                $attachment = ['id' => $mediaId];
                if ($media['type'] === 'document') {
                    $attachment['filename'] = $media['filename'];
                }
                if ($body !== null) {
                    $attachment['caption'] = $body;
                }
                $payload = ['type' => $media['type'], $media['type'] => $attachment];
                $this->db->update('whats_app_message', [
                    'media' => json_encode(['id' => $mediaId, 'filename' => $media['filename']], JSON_THROW_ON_ERROR),
                ], ['id' => $id]);
                $this->assertWindow($this->conversations->get($conversation), $input->type);
            }
            $startedSend = true;
            $waId = $this->client->send($recipient, $payload, $input->key);
            $this->db->transactional(function () use ($id, $waId): void {
                $this->db->update('whats_app_message', ['wa_id' => $waId], ['id' => $id]);
                $this->db->update('whats_app_message', ['status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s'), 'error_code' => null], ['id' => $id, 'status' => 'sending']);
                $this->deliveries->apply($id, $waId);
            });
        } catch (\Throwable $exception) {
            $uncertain = $startedSend && ($exception instanceof MetaException ? $exception->uncertain : !($exception instanceof \DomainException));
            $this->db->update('whats_app_message', [
                'status' => $uncertain ? 'uncertain' : 'failed', 'error_code' => $exception instanceof MetaException ? $exception->metaCode : 'local',
            ], ['id' => $id, 'status' => 'sending']);
            throw $exception;
        }

        return $this->existing($conversation, $input->key);
    }

    private function assertWindow(array $chat, string $type): void
    {
        if ($type !== 'template' && !$this->isWindowOpen($chat)) {
            throw new \DomainException('La fenêtre de 24 heures est fermée. Sélectionnez un modèle approuvé par Meta.');
        }
    }

    private function isWindowOpen(array $chat): bool
    {
        return $chat['last_inbound_at'] !== null && strtotime($chat['last_inbound_at'].' UTC') > time() - 86400;
    }

    private function existing(int $conversation, string $key): ?array
    {
        $row = $this->db->fetchAssociative('SELECT id, conversation_id, status FROM whats_app_message WHERE request_key = ?', [$key]);
        if ($row && (int) $row['conversation_id'] !== $conversation) {
            throw new ConflictHttpException('Identifiant d’envoi déjà utilisé.');
        }

        return $row ? ['id' => (int) $row['id'], 'status' => $row['status']] : null;
    }

    private function validateMedia(?UploadedFile $upload, string $caption): array
    {
        if (!$upload?->isValid()) {
            throw new \DomainException('Sélectionnez un fichier valide.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getPathname());
        $size = $upload->getSize();
        $type = is_string($mime) && is_int($size) ? MediaPolicy::identify($mime, $size) : null;
        if ($type === null || (mb_strlen($caption) > 1024) || ($caption !== '' && in_array($type, ['audio', 'sticker'], true))) {
            throw new \DomainException('Format, taille ou légende de la pièce jointe non pris en charge.');
        }

        return ['type' => $type, 'mime' => $mime, 'filename' => MediaPolicy::filename($upload->getClientOriginalName())];
    }
}

