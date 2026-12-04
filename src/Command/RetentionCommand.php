<?php

namespace App\Command;

use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:data:purge', description: 'Applique la durée de conservation des données HOPIC.')]
final class RetentionCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly OperationsRepository $operations, private readonly int $retentionDays)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->retentionDays < 1 || $this->retentionDays > 3650) {
            $output->writeln('DATA_RETENTION_DAYS doit être compris entre 1 et 3650.');

            return self::INVALID;
        }
        $before = gmdate('Y-m-d H:i:s', time() - $this->retentionDays * 86400);
        $this->db->transactional(function () use ($before): void {
            $this->db->executeStatement(
                "DELETE q FROM messenger_messages q JOIN webhook_event e ON CAST(q.body AS UNSIGNED) = e.id
                 WHERE q.queue_name IN ('webhook','failed') AND e.received_at < ?", [$before],
            );
            $this->db->executeStatement('DELETE FROM webhook_event WHERE received_at < ?', [$before]);
            foreach (['delivery_receipt' => 'occurred_at', 'conversation_note' => 'created_at', 'api_request_log' => 'created_at', 'audit_log' => 'created_at'] as $table => $column) {
                $this->db->executeStatement("DELETE FROM $table WHERE $column < ?", [$before]);
            }
            $this->db->executeStatement(
                "UPDATE whats_app_message SET status = 'uncertain', error_code = 'interrupted' WHERE status = 'sending' AND created_at < ?",
                [gmdate('Y-m-d H:i:s', time() - 300)],
            );
            $this->db->executeStatement(
                "UPDATE conversation SET order_questionnaire = NULL
                 WHERE JSON_UNQUOTE(JSON_EXTRACT(order_questionnaire, '$.startedAt')) < ?", [$before],
            );
            $this->db->executeStatement(
                "UPDATE conversation c JOIN whats_app_message m ON m.id = c.last_message
                 SET c.last_message = NULL, c.last_message_at = NULL, c.unread = 0 WHERE m.created_at < ?", [$before],
            );
            $this->db->executeStatement('DELETE FROM whats_app_message WHERE created_at < ?', [$before]);
            $this->db->executeStatement(
                'DELETE p FROM whats_app_contact p LEFT JOIN conversation c ON p.id = c.contact_id
                 WHERE COALESCE(p.last_activity, p.created_at) < ?
                 AND NOT EXISTS (SELECT 1 FROM whats_app_message m WHERE m.conversation_id = c.id)
                 AND NOT EXISTS (SELECT 1 FROM conversation_note n WHERE n.conversation_id = c.id)', [$before],
            );
            $this->operations->audit(null, 'retention.purge', 'application');
        });
        $output->writeln('Durée de conservation appliquée.');

        return self::SUCCESS;
    }
}

