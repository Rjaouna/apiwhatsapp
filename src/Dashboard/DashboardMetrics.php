<?php

namespace App\Dashboard;

use App\Dto\DateRange;
use Doctrine\DBAL\Connection;

final readonly class DashboardMetrics
{
    public function __construct(private Connection $db) {}

    public function read(DateRange $range): array
    {
        $parameters = $range->bounds();
        $messages = $this->db->fetchAssociative(
            "SELECT COALESCE(SUM(direction = 'inbound'), 0) AS inbound,
             COALESCE(SUM(direction = 'outbound' AND status IN ('sent','delivered','read')), 0) AS outbound
             FROM whats_app_message WHERE created_at >= ? AND created_at < ?", $parameters,
        );
        $events = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS events, COALESCE(SUM(status = 'processed'), 0) AS processed,
             COALESCE(SUM(status IN ('pending','processing')), 0) AS waiting, COALESCE(SUM(status = 'failed'), 0) AS failed,
             AVG(CASE WHEN status = 'processed' THEN duration_ms END) AS processing
             FROM webhook_event WHERE received_at >= ? AND received_at < ?", $parameters,
        );
        $kpis = $messages + $events + $this->db->fetchAssociative(
            "SELECT COUNT(CASE WHEN status = 'active' THEN 1 END) AS active, COALESCE(SUM(unread), 0) AS unread FROM conversation",
        ) + [
            'contacts' => $this->db->fetchOne('SELECT COUNT(*) FROM whats_app_contact WHERE created_at >= ? AND created_at < ?', $parameters),
            'apiRate' => $this->db->fetchOne(
                "SELECT ROUND(100 * AVG(status = 'success'), 1) FROM api_request_log WHERE created_at >= ? AND created_at < ?", $parameters,
            ),
            'response' => $this->responseTime($parameters),
        ];

        return [
            'kpis' => $kpis,
            'daily' => $this->messages($range, false),
            'hourly' => $this->messages($range, true),
            'deliveries' => $this->groups('whats_app_message', 'status', 'created_at', $parameters, "AND direction = 'outbound'"),
            'messageTypes' => $this->groups('whats_app_message', 'type', 'created_at', $parameters),
            'eventTypes' => $this->groups('webhook_event', 'event_type', 'received_at', $parameters),
            'apiErrors' => $this->apiErrors($range),
            'recent' => $this->db->fetchAllAssociative(
                'SELECT id, event_type, direction, status, received_at, duration_ms FROM webhook_event ORDER BY received_at DESC, id DESC LIMIT 8',
            ),
            'technical' => $this->technical(),
        ];
    }

    private function responseTime(array $parameters): mixed
    {
        return $this->db->fetchOne(
            "SELECT AVG(delay.seconds) FROM (
                SELECT TIMESTAMPDIFF(SECOND, m.created_at, (
                    SELECT o.created_at FROM whats_app_message o
                    WHERE o.conversation_id = m.conversation_id AND o.direction = 'outbound'
                    AND o.status IN ('sent', 'delivered', 'read') AND o.created_at >= m.created_at
                    AND o.created_at < DATE_ADD(m.created_at, INTERVAL 1 DAY)
                    ORDER BY o.created_at LIMIT 1
                )) AS seconds FROM whats_app_message m WHERE m.direction = 'inbound' AND m.created_at >= ? AND m.created_at < ?
            ) delay", $parameters,
        );
    }

    private function messages(DateRange $range, bool $hourly): array
    {
        [$date, $offsets] = $this->localTime($range);
        $bucket = $hourly ? "DATE_FORMAT($date, '%H:00')" : "DATE_FORMAT($date, '%Y-%m-%d')";
        $rows = $this->db->fetchAllAssociativeIndexed(
            "SELECT $bucket AS bucket, SUM(direction = 'inbound') AS inbound,
             SUM(direction = 'outbound' AND status IN ('sent','delivered','read')) AS outbound
             FROM whats_app_message WHERE created_at >= ? AND created_at < ? GROUP BY bucket",
            [...$offsets, ...$range->bounds()],
        );
        $series = [];
        if ($hourly) {
            for ($hour = 0; $hour < 24; ++$hour) {
                $label = sprintf('%02d:00', $hour);
                $series[] = ['label' => $label] + ($rows[$label] ?? ['inbound' => 0, 'outbound' => 0]);
            }
        } else {
            foreach (new \DatePeriod($range->start, new \DateInterval('P1D'), $range->end) as $day) {
                $label = $day->format('Y-m-d');
                $series[] = ['label' => $label] + ($rows[$label] ?? ['inbound' => 0, 'outbound' => 0]);
            }
        }

        return $series;
    }

    private function apiErrors(DateRange $range): array
    {
        [$date, $offsets] = $this->localTime($range);
        $counts = $this->db->fetchAllKeyValue(
            "SELECT DATE_FORMAT($date, '%Y-%m-%d') AS bucket, COUNT(*) FROM api_request_log
             WHERE created_at >= ? AND created_at < ? AND status = 'error' GROUP BY bucket",
            [...$offsets, ...$range->bounds()],
        );
        $rows = [];
        foreach (new \DatePeriod($range->start, new \DateInterval('P1D'), $range->end) as $day) {
            $label = $day->format('Y-m-d');
            $rows[] = ['label' => $label, 'value' => $counts[$label] ?? 0];
        }

        return $rows;
    }

    private function groups(string $table, string $field, string $date, array $parameters, string $extra = ''): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT $field AS label, COUNT(*) AS value FROM $table WHERE $date >= ? AND $date < ? $extra
             GROUP BY $field ORDER BY value DESC, label LIMIT 11", $parameters,
        );
    }

    private function localTime(DateRange $range): array
    {
        $transitions = $range->start->getTimezone()->getTransitions($range->start->getTimestamp(), $range->end->getTimestamp());
        if (!is_array($transitions) || count($transitions) <= 1) {
            return ['TIMESTAMPADD(SECOND, ?, created_at)', [$range->start->getOffset()]];
        }
        $cases = [];
        $parameters = [];
        foreach (array_reverse(array_slice($transitions, 1)) as $transition) {
            $cases[] = 'WHEN created_at >= ? THEN ?';
            array_push($parameters, gmdate('Y-m-d H:i:s', $transition['ts']), $transition['offset']);
        }
        $parameters[] = $transitions[0]['offset'];

        return ['TIMESTAMPADD(SECOND, CASE '.implode(' ', $cases).' ELSE ? END, created_at)', $parameters];
    }

    private function technical(): array
    {
        $queue = $this->db->fetchAllKeyValue('SELECT queue_name, COUNT(*) FROM messenger_messages GROUP BY queue_name');
        $worker = $this->db->fetchOne('SELECT MAX(started_at) FROM webhook_attempt');

        return [
            'lastWebhook' => $this->db->fetchOne('SELECT MAX(received_at) FROM webhook_event'),
            'lastSuccess' => $this->db->fetchOne("SELECT MAX(created_at) FROM api_request_log WHERE status = 'success'"),
            'lastWorkerActivity' => $worker,
            'pending' => $queue['webhook'] ?? 0,
            'failed' => $queue['failed'] ?? 0,
            'lastError' => $this->db->fetchAssociative(
                "SELECT endpoint, http_code, correlation, created_at FROM api_request_log WHERE status = 'error' ORDER BY created_at DESC, id DESC LIMIT 1",
            ) ?: null,
        ];
    }
}

