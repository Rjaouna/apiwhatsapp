<?php

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ConversationRepository
{
    public function __construct(private Connection $db) {}

    public function open(string $waId, ?string $name, string $createdAt, ?string $activity = null): int
    {
        $phone = preg_match('/^[1-9]\d{6,14}$/D', $waId) ? $waId : null;
        $this->db->executeStatement(
            'INSERT INTO whats_app_contact (wa_id, phone, name, created_at, last_activity) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id),
             name = IF(VALUES(last_activity) IS NOT NULL AND (last_activity IS NULL OR last_activity <= VALUES(last_activity)), COALESCE(VALUES(name), name), name),
             last_activity = COALESCE(GREATEST(last_activity, VALUES(last_activity)), last_activity, VALUES(last_activity))',
            [$waId, $phone, $name, $createdAt, $activity],
        );
        $contact = (int) $this->db->lastInsertId();
        $this->db->executeStatement(
            "INSERT INTO conversation (contact_id, status, mode, unread, created_at) VALUES (?, 'active', 'manual', 0, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [$contact, $createdAt],
        );

        return (int) $this->db->lastInsertId();
    }

    public function touch(int $conversation, int $message, string $at, bool $inbound, ?string $windowAt = null): void
    {
        $this->db->executeStatement(
            "UPDATE conversation SET
             status = CASE WHEN ? = 1 AND (last_message_at IS NULL OR last_message_at <= ?) THEN 'active' ELSE status END,
             unread = unread + ?,
             last_message = CASE WHEN last_message_at IS NULL OR last_message_at <= ? THEN ? ELSE last_message END,
             last_message_at = COALESCE(GREATEST(last_message_at, ?), ?),
             last_inbound_at = COALESCE(GREATEST(last_inbound_at, ?), last_inbound_at, ?)
             WHERE id = ?",
            [(int) $inbound, $at, (int) $inbound, $at, $message, $at, $at, $windowAt, $windowAt, $conversation],
        );
    }

    public function get(int $id): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT c.*, p.name AS contact_name, p.phone, p.wa_id, p.last_activity, u.name AS assignee
             FROM conversation c JOIN whats_app_contact p ON p.id = c.contact_id
             LEFT JOIN app_user u ON u.id = c.assignee_id WHERE c.id = ?', [$id],
        );

        if (!$row) {
            throw new NotFoundHttpException('Conversation introuvable.');
        }
        unset($row['order_questionnaire']);

        return $row;
    }

    public function list(string $search, string $status, int $page): array
    {
        $where = ['(p.name LIKE ? OR p.wa_id LIKE ?)'];
        $parameters = ['%'.$search.'%', '%'.$search.'%'];
        if (in_array($status, ['active', 'archived'], true)) {
            $where[] = 'c.status = ?';
            $parameters[] = $status;
        }
        $offset = ($page - 1) * 30;
        $rows = $this->db->fetchAllAssociative(
            'SELECT c.id, c.status, c.unread, c.last_message_at, p.name, p.phone, m.body, m.type
             FROM conversation c JOIN whats_app_contact p ON p.id = c.contact_id LEFT JOIN whats_app_message m ON m.id = c.last_message
             WHERE '.implode(' AND ', $where)." ORDER BY c.last_message_at DESC, c.id DESC LIMIT 31 OFFSET $offset",
            $parameters,
        );

        return ['rows' => array_slice($rows, 0, 30), 'more' => count($rows) > 30];
    }

    public function messages(int $conversation, ?int $before): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, direction, type, body, media, status, error_code, order_alert_status, created_at
             FROM whats_app_message WHERE conversation_id = ?'.($before === null ? '' : ' AND id < ?').' ORDER BY id DESC LIMIT 41',
            $before === null ? [$conversation] : [$conversation, $before],
        );
        $page = array_reverse(array_slice($rows, 0, 40));
        foreach ($page as &$row) {
            $media = $row['media'] === null ? null : json_decode($row['media'], true, 16, JSON_THROW_ON_ERROR);
            $row['media'] = isset($media['id']) ? ['available' => true, 'filename' => $media['filename'] ?? null] : null;
        }

        return ['rows' => $page, 'before' => count($rows) > 40 ? $page[0]['id'] : null];
    }

    public function notes(int $conversation): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT n.body, n.created_at, u.name AS author FROM conversation_note n LEFT JOIN app_user u ON u.id = n.author_id
             WHERE n.conversation_id = ? ORDER BY n.id DESC LIMIT 100', [$conversation],
        );
    }

    public function canAutoReply(int $conversation, int $inbound): bool
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 86400);

        return (bool) $this->db->fetchOne(
            "SELECT c.id FROM conversation c JOIN whats_app_message m ON m.conversation_id = c.id
             WHERE c.id = ? AND m.id = ? AND c.status = 'active' AND c.mode <> 'human'
             AND c.last_inbound_at > ? AND m.created_at = c.last_inbound_at
             AND m.type IN ('text', 'audio') AND m.direction = 'inbound' AND TRIM(m.body) <> ''
             AND NOT EXISTS (SELECT 1 FROM whats_app_message later WHERE later.conversation_id = c.id AND later.id > m.id
                 AND ((later.direction = 'inbound' AND (
                         (later.type = 'text' AND TRIM(later.body) <> '')
                         OR (later.type = 'audio' AND later.media IS NOT NULL AND later.created_at >= m.created_at)))
                      OR (later.direction = 'outbound' AND later.status <> 'failed')))",
            [$conversation, $inbound, $cutoff],
        );
    }

    public function assistantHistory(int $conversation): array
    {
        return array_reverse($this->db->fetchAllAssociative(
            "SELECT direction, type, body, order_alert_status FROM whats_app_message WHERE conversation_id = ? AND TRIM(body) <> ''
             AND ((direction = 'inbound' AND type IN ('text', 'audio'))
                 OR (direction = 'outbound' AND type = 'text' AND status IN ('sent', 'delivered', 'read')))
             ORDER BY id DESC LIMIT 8", [$conversation],
        ));
    }

    public function canSendOrderAcknowledgment(int $conversation, int $inbound): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT c.id FROM conversation c JOIN whats_app_message m ON m.conversation_id = c.id
             WHERE c.id = ? AND m.id = ? AND c.status = 'active' AND c.mode <> 'human'
             AND c.last_inbound_at > ? AND m.direction = 'inbound' AND m.order_alert_status = 'sent'
             AND NOT EXISTS (SELECT 1 FROM whats_app_message later WHERE later.conversation_id = c.id
                 AND later.id > m.id AND later.direction = 'outbound' AND later.status <> 'failed')",
            [$conversation, $inbound, gmdate('Y-m-d H:i:s', time() - 86400)],
        );
    }

    public function orderAlertHistory(int $conversation, int $inbound): array
    {
        return array_reverse($this->db->fetchAllAssociative(
            "SELECT direction, type, body FROM whats_app_message WHERE conversation_id = ? AND id <= ?
             AND (direction = 'inbound' OR status IN ('sent', 'delivered', 'read'))
             ORDER BY id DESC LIMIT 6", [$conversation, $inbound],
        ));
    }
}

