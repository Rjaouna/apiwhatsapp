<?php

namespace App\Messaging;

use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use App\WhatsApp\WhatsAppClient;
use Doctrine\DBAL\Connection;

final readonly class ConversationActions
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private OperationsRepository $operations,
        private WhatsAppClient $client,
    ) {}

    public function update(int $id, int $actor, string $status, ?int $assignee): void
    {
        $this->conversations->get($id);
        if (!in_array($status, ['active', 'archived'], true)
            || ($assignee !== null && !$this->db->fetchOne('SELECT id FROM app_user WHERE id = ? AND active = 1', [$assignee]))) {
            throw new \DomainException('Statut de conversation ou collaborateur invalide.');
        }
        $this->db->transactional(function () use ($id, $actor, $status, $assignee): void {
            $this->db->update('conversation', ['status' => $status, 'assignee_id' => $assignee], ['id' => $id]);
            $this->operations->audit($actor, 'conversation.update', 'conversation:'.$id, ['status' => $status, 'assignee' => $assignee]);
        });
    }

    public function note(int $id, int $actor, string $text): void
    {
        $this->conversations->get($id);
        if ($text === '') {
            throw new \DomainException('Saisissez une note.');
        }
        $this->db->transactional(function () use ($id, $actor, $text): void {
            $this->db->insert('conversation_note', ['conversation_id' => $id, 'author_id' => $actor, 'body' => $text, 'created_at' => gmdate('Y-m-d H:i:s')]);
            $this->operations->audit($actor, 'conversation.note', 'conversation:'.$id);
        });
    }

    public function pauseAssistant(int $id, int $actor, bool $paused): void
    {
        $this->conversations->get($id);
        $this->db->transactional(function () use ($id, $actor, $paused): void {
            $this->db->update('conversation', ['mode' => $paused ? 'human' : 'manual'], ['id' => $id]);
            $this->operations->audit($actor, 'assistant.conversation', 'conversation:'.$id, ['paused' => $paused]);
        });
    }

    public function acknowledge(int $id, int $through): void
    {
        $this->conversations->get($id);
        $recent = $this->db->transactional(function () use ($id, $through): array|false {
            $this->db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$id]);
            $recent = $this->db->fetchAssociative(
                "SELECT wa_id, created_at FROM whats_app_message WHERE conversation_id = ? AND direction = 'inbound'
                 AND read_at IS NULL AND id <= ? ORDER BY id DESC LIMIT 1", [$id, $through],
            );
            $count = $this->db->executeStatement(
                "UPDATE whats_app_message SET read_at = ? WHERE conversation_id = ? AND direction = 'inbound' AND read_at IS NULL AND id <= ?",
                [gmdate('Y-m-d H:i:s'), $id, $through],
            );
            $this->db->executeStatement('UPDATE conversation SET unread = GREATEST(unread - ?, 0) WHERE id = ?', [$count, $id]);

            return $recent;
        });
        if ($recent && strtotime($recent['created_at'].' UTC') > time() - 30 * 86400) {
            $this->client->markRead($recent['wa_id']);
        }
    }

    public function agents(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, name FROM app_user WHERE active = 1 ORDER BY name');
    }
}

