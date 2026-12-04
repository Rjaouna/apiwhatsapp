<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204223000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enregistre les questions et réponses en cours avant une alerte de commande.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD order_questionnaire JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM conversation WHERE order_questionnaire IS NOT NULL LIMIT 1'),
            'Des demandes de commande sont en cours de qualification.');
        $this->addSql('ALTER TABLE conversation DROP order_questionnaire');
    }
}
