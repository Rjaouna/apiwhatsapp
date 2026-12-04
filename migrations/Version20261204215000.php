<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204215000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suivi de l’alerte de commande et de sa confirmation WhatsApp.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE whats_app_message ADD order_alert_status VARCHAR(16) DEFAULT NULL, ADD order_acknowledgment TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE whats_app_message DROP order_alert_status, DROP order_acknowledgment');
    }
}
