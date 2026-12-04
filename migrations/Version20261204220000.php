<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Réactive l’agent dans les conversations mises en pause par les anciennes alertes de commande.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE conversation c
            JOIN (
                SELECT resource, MAX(id) AS reservation_id
                FROM audit_log
                WHERE action = 'assistant.order_reserved'
                GROUP BY resource
            ) reservation ON reservation.resource = CONCAT('conversation:', c.id)
            SET c.mode = 'manual'
            WHERE c.mode = 'human'
              AND NOT EXISTS (
                  SELECT 1 FROM audit_log later
                  WHERE later.resource = reservation.resource AND later.id > reservation.reservation_id
                    AND later.action IN ('assistant.conversation', 'assistant.handoff')
                  FOR UPDATE
              )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les conversations réactivées ont pu être traitées depuis la mise à jour.');
    }
}
