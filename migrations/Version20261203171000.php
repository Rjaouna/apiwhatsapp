<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203171000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Catalogue CSV et configuration chiffrée de l’agent IA.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE application_setting MODIFY setting_value TEXT NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE stock_item (
                reference VARCHAR(100) NOT NULL,
                brand VARCHAR(100) NOT NULL,
                label VARCHAR(255) NOT NULL,
                price_minor INT NOT NULL,
                currency VARCHAR(3) NOT NULL,
                quantity INT NOT NULL,
                PRIMARY KEY (reference, brand)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM application_setting WHERE setting_key IN ('stock.path', 'stock.import', 'assistant.config')");
        $this->addSql('DROP TABLE stock_item');
        $this->addSql('ALTER TABLE application_setting MODIFY setting_value VARCHAR(255) NOT NULL');
    }
}
