<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Désignations longues, références alternatives et informations véhicule du catalogue.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE stock_item
                MODIFY label TEXT NOT NULL,
                ADD cross_reference VARCHAR(100) DEFAULT NULL,
                ADD oem VARCHAR(100) DEFAULT NULL,
                ADD web_code VARCHAR(100) DEFAULT NULL,
                ADD vehicle VARCHAR(100) DEFAULT NULL,
                ADD vehicle_years VARCHAR(100) DEFAULT NULL,
                ADD family VARCHAR(100) DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM stock_item WHERE CHAR_LENGTH(label) > 255 LIMIT 1'),
            'Le catalogue contient des désignations trop longues pour le schéma précédent.');
        $this->addSql(<<<'SQL'
            ALTER TABLE stock_item
                MODIFY label VARCHAR(255) NOT NULL,
                DROP cross_reference,
                DROP oem,
                DROP web_code,
                DROP vehicle,
                DROP vehicle_years,
                DROP family
        SQL);
    }
}
