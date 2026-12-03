<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203105607 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comparaison sensible à la casse des identifiants Meta.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_receipt CHANGE wa_id wa_id VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`');
        $this->addSql(<<<'SQL'
            ALTER TABLE
                webhook_event
            CHANGE
                external_id external_id VARCHAR(255) DEFAULT NULL COLLATE `utf8mb4_bin`
        SQL);
        $this->addSql('ALTER TABLE whats_app_contact CHANGE wa_id wa_id VARCHAR(191) NOT NULL COLLATE `utf8mb4_bin`');
        $this->addSql(<<<'SQL'
            ALTER TABLE
                whats_app_message
            CHANGE
                wa_id wa_id VARCHAR(255) DEFAULT NULL COLLATE `utf8mb4_bin`
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_receipt CHANGE wa_id wa_id VARCHAR(255) NOT NULL');
        $this->addSql('ALTER TABLE webhook_event CHANGE external_id external_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE whats_app_contact CHANGE wa_id wa_id VARCHAR(191) NOT NULL');
        $this->addSql('ALTER TABLE whats_app_message CHANGE wa_id wa_id VARCHAR(255) DEFAULT NULL');
    }
}
