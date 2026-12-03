<?php

namespace App\Repository;

use App\Webhook\PayloadCipher;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ContactRepository
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private OperationsRepository $operations,
        private PayloadCipher $cipher,
    ) {}

    public function list(string $search, int $page): array
    {
        $offset = ($page - 1) * 30;
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.id, p.name, p.phone, p.wa_id, p.last_activity, p.created_at, c.id AS conversation_id
             FROM whats_app_contact p LEFT JOIN conversation c ON p.id = c.contact_id
             WHERE p.name LIKE ? OR p.wa_id LIKE ? ORDER BY p.created_at DESC, p.id DESC LIMIT 31 OFFSET $offset",
            ['%'.$search.'%', '%'.$search.'%'],
        );

        return ['rows' => array_slice($rows, 0, 30), 'more' => count($rows) > 30];
    }

    public function create(string $phone, string $name, int $actor): int
    {
        return $this->db->transactional(function () use ($phone, $name, $actor): int {
            $conversation = $this->conversations->open($phone, $name === '' ? null : $name, gmdate('Y-m-d H:i:s'));
            $id = (int) $this->db->fetchOne('SELECT contact_id FROM conversation WHERE id = ?', [$conversation]);
            $this->operations->audit($actor, 'contact.open', 'contact:'.$id);

            return $conversation;
        });
    }

    public function rename(int $id, string $name, int $actor): void
    {
        $this->db->transactional(function () use ($id, $name, $actor): void {
            $this->get($id);
            $this->db->update('whats_app_contact', ['name' => $name === '' ? null : $name], ['id' => $id]);
            $this->operations->audit($actor, 'contact.update', 'contact:'.$id);
        });
    }

    public function erase(int $id, int $actor): void
    {
        $this->db->transactional(function () use ($id, $actor): void {
            $contact = $this->get($id);
            $conversation = $this->db->fetchOne('SELECT id FROM conversation WHERE contact_id = ? FOR UPDATE', [$id]);
            if ($conversation && $this->db->fetchOne(
                "SELECT 1 FROM whats_app_message WHERE conversation_id = ? AND status = 'sending' AND created_at >= ? LIMIT 1",
                [$conversation, gmdate('Y-m-d H:i:s', time() - 300)],
            )) {
                throw new ConflictHttpException('Un envoi est en cours. Réessayez après sa confirmation.');
            }
            if (!$this->cipher->isConfigured() && $this->db->fetchOne('SELECT 1 FROM webhook_event LIMIT 1')) {
                throw new \DomainException('Rétablissez la clé webhook avant d’effacer les événements associés.');
            }
            if ($this->cipher->isConfigured()) {
                $subject = $this->cipher->subjectKey($contact['wa_id']);
                $this->db->executeStatement(
                    "DELETE q FROM messenger_messages q JOIN webhook_event e ON CAST(q.body AS UNSIGNED) = e.id
                     WHERE q.queue_name IN ('webhook','failed') AND e.subject_key = ?", [$subject],
                );
                $this->db->delete('webhook_event', ['subject_key' => $subject]);
            }
            $this->db->executeStatement(
                'DELETE r FROM delivery_receipt r JOIN whats_app_message m ON r.wa_id = m.wa_id
                 JOIN conversation c ON m.conversation_id = c.id WHERE c.contact_id = ?', [$id],
            );
            $this->db->delete('whats_app_contact', ['id' => $id]);
            $this->operations->audit($actor, 'contact.erase', 'contact:'.$id);
        });
    }

    private function get(int $id): array
    {
        return $this->db->fetchAssociative('SELECT id, wa_id FROM whats_app_contact WHERE id = ? FOR UPDATE', [$id])
            ?: throw new NotFoundHttpException('Contact introuvable.');
    }
}

