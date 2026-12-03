<?php

namespace App\Repository;

use App\Dto\DateRange;
use App\Webhook\PayloadCipher;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class EventRepository
{
    private const string COLUMNS = 'id, event_type, direction, external_id, correlation, status, attempts, received_at, processed_at, duration_ms, error';

    public function __construct(private Connection $db, private PayloadCipher $cipher) {}

    public function list(string $search, string $status, string $type, ?DateRange $range, int $page): array
    {
        [$where, $parameters] = $this->filter($search, $status, $type, $range);
        $offset = ($page - 1) * 30;
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM webhook_event'.$where, $parameters);
        $rows = $this->db->fetchAllAssociative('SELECT '.self::COLUMNS." FROM webhook_event$where ORDER BY received_at DESC, id DESC LIMIT 30 OFFSET $offset", $parameters);
        $types = $this->db->fetchFirstColumn('SELECT DISTINCT event_type FROM webhook_event ORDER BY event_type LIMIT 250');

        return ['rows' => $rows, 'more' => $total > $page * 30, 'total' => $total, 'types' => $types];
    }

    public function export(string $search, string $status, string $type, ?DateRange $range): iterable
    {
        [$where, $parameters] = $this->filter($search, $status, $type, $range);

        return $this->db->iterateAssociative(
            'SELECT id, received_at, event_type, direction, status, attempts, duration_ms, correlation FROM webhook_event'
            .$where.' ORDER BY received_at DESC, id DESC LIMIT 10000', $parameters,
        );
    }

    public function detail(int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT '.self::COLUMNS.', encrypted_payload FROM webhook_event WHERE id = ?', [$id]);
        if (!$row) {
            throw new NotFoundHttpException('Événement introuvable.');
        }
        try {
            $row['payload'] = $this->redact($this->cipher->decrypt($row['encrypted_payload']));
        } catch (\RuntimeException | \JsonException) {
            $row['payload'] = ['information' => 'Payload indisponible.'];
        }
        unset($row['encrypted_payload']);
        $row['history'] = $this->db->fetchAllAssociative(
            'SELECT attempt, status, started_at, duration_ms, error FROM webhook_attempt WHERE event_id = ? ORDER BY attempt DESC', [$id],
        );

        return $row;
    }

    private function filter(string $search, string $status, string $type, ?DateRange $range): array
    {
        $terms = [];
        $parameters = [];
        if ($search !== '') {
            $terms[] = '(event_type LIKE ? OR correlation LIKE ? OR external_id LIKE ? OR CAST(id AS CHAR) = ?)';
            $parameters = ['%'.$search.'%', '%'.$search.'%', '%'.$search.'%', $search];
        }
        if ($status !== '') {
            $terms[] = 'status = ?';
            $parameters[] = $status;
        }
        if ($type !== '') {
            $terms[] = 'event_type = ?';
            $parameters[] = $type;
        }
        if ($range !== null) {
            $terms[] = 'received_at >= ? AND received_at < ?';
            array_push($parameters, ...$range->bounds());
        }

        return [$terms === [] ? '' : ' WHERE '.implode(' AND ', $terms), $parameters];
    }

    private function redact(array $payload, int $depth = 0): array
    {
        if ($depth > 8) {
            return ['…'];
        }
        $clean = [];
        $objects = ['message', 'status', 'contact', 'change', 'value', 'errors', 'text', 'image', 'audio', 'video', 'document', 'location', 'interactive', 'metadata'];
        $labels = ['type', 'status', 'field', 'messaging_product', 'mime_type'];
        foreach (array_slice($payload, 0, 60, true) as $key => $value) {
            if (is_int($key) || in_array($key, $objects, true)) {
                if (is_array($value)) {
                    $clean[$key] = $this->redact($value, $depth + 1);
                    continue;
                }
            }
            if (in_array($key, $labels, true) && is_string($value) && preg_match('#^[a-zA-Z_/]{1,60}$#D', $value)) {
                $clean[$key] = $value;
            } elseif (($key === 'code' || $key === 'timestamp') && (is_int($value) || (is_string($value) && ctype_digit($value)))) {
                $clean[$key] = $value;
            } elseif (in_array($key, [...$objects, 'id', 'wa_id', 'phone_number_id', 'from', 'recipient_id', 'body', 'caption', 'name', 'url', 'latitude', 'longitude'], true)) {
                $clean[$key] = '[masqué]';
            } else {
                $clean['_champs_masqués'] = ($clean['_champs_masqués'] ?? 0) + 1;
            }
        }

        return $clean;
    }
}

