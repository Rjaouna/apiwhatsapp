<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203102846 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables Hopic et du transport Messenger Doctrine.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE api_request_log (
                id INT AUTO_INCREMENT NOT NULL,
                method VARCHAR(8) NOT NULL,
                endpoint VARCHAR(64) NOT NULL,
                http_code INT NOT NULL,
                duration_ms INT NOT NULL,
                status VARCHAR(16) NOT NULL,
                correlation VARCHAR(32) NOT NULL,
                technical JSON DEFAULT NULL,
                created_at DATETIME NOT NULL,
                INDEX api_date (created_at),
                INDEX api_status (status, created_at),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE app_user (
                id INT AUTO_INCREMENT NOT NULL,
                name VARCHAR(120) NOT NULL,
                email VARCHAR(190) NOT NULL,
                password VARCHAR(255) NOT NULL,
                roles JSON NOT NULL,
                active TINYINT NOT NULL,
                last_login_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_88BDF3E9E7927C74 (email),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE application_setting (
                id INT AUTO_INCREMENT NOT NULL,
                setting_key VARCHAR(100) NOT NULL,
                setting_value VARCHAR(255) NOT NULL,
                description VARCHAR(255) NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_74CABDAB5FA1E697 (setting_key),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE audit_log (
                id INT AUTO_INCREMENT NOT NULL,
                action VARCHAR(64) NOT NULL,
                resource VARCHAR(100) NOT NULL,
                metadata JSON DEFAULT NULL,
                created_at DATETIME NOT NULL,
                actor_id INT DEFAULT NULL,
                INDEX audit_date (created_at),
                INDEX IDX_F6E1C0F510DAF24A (actor_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE conversation (
                id INT AUTO_INCREMENT NOT NULL,
                status VARCHAR(16) NOT NULL,
                mode VARCHAR(16) NOT NULL,
                unread INT NOT NULL,
                last_message INT DEFAULT NULL,
                last_message_at DATETIME DEFAULT NULL,
                last_inbound_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                contact_id INT NOT NULL,
                assignee_id INT DEFAULT NULL,
                UNIQUE INDEX UNIQ_8A8E26E9E7A1254A (contact_id),
                INDEX conversation_activity (last_message_at),
                INDEX conversation_status (status, last_message_at),
                INDEX IDX_8A8E26E959EC7D60 (assignee_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE conversation_note (
                id INT AUTO_INCREMENT NOT NULL,
                body LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                conversation_id INT NOT NULL,
                author_id INT DEFAULT NULL,
                INDEX note_date (created_at),
                INDEX IDX_18C299089AC0396 (conversation_id),
                INDEX IDX_18C29908F675F31B (author_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE delivery_receipt (
                id INT AUTO_INCREMENT NOT NULL,
                wa_id VARCHAR(255) NOT NULL,
                event_key VARCHAR(64) NOT NULL,
                status VARCHAR(20) NOT NULL,
                occurred_at DATETIME NOT NULL,
                error_code VARCHAR(40) DEFAULT NULL,
                UNIQUE INDEX UNIQ_5987099B9B5F6E7A (event_key),
                INDEX receipt_message (wa_id, occurred_at),
                INDEX receipt_date (occurred_at),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE webhook_attempt (
                id INT AUTO_INCREMENT NOT NULL,
                attempt INT NOT NULL,
                status VARCHAR(16) NOT NULL,
                started_at DATETIME NOT NULL,
                duration_ms INT DEFAULT NULL,
                error VARCHAR(120) DEFAULT NULL,
                event_id INT NOT NULL,
                INDEX event_attempt (event_id, attempt),
                INDEX IDX_36715CFE71F7E88B (event_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE webhook_event (
                id INT AUTO_INCREMENT NOT NULL,
                event_type VARCHAR(100) NOT NULL,
                direction VARCHAR(12) DEFAULT NULL,
                external_id VARCHAR(255) DEFAULT NULL,
                subject_key VARCHAR(64) DEFAULT NULL,
                idempotency_key VARCHAR(64) NOT NULL,
                correlation VARCHAR(32) NOT NULL,
                encrypted_payload MEDIUMTEXT NOT NULL,
                status VARCHAR(16) NOT NULL,
                attempts INT NOT NULL,
                received_at DATETIME NOT NULL,
                processed_at DATETIME DEFAULT NULL,
                duration_ms INT DEFAULT NULL,
                error VARCHAR(120) DEFAULT NULL,
                UNIQUE INDEX UNIQ_B17EEFDE7FD1C147 (idempotency_key),
                INDEX event_date (received_at, id),
                INDEX event_status (status, received_at),
                INDEX event_type (event_type, received_at),
                INDEX event_external (external_id),
                INDEX event_subject (subject_key),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE whats_app_contact (
                id INT AUTO_INCREMENT NOT NULL,
                wa_id VARCHAR(191) NOT NULL,
                phone VARCHAR(20) DEFAULT NULL,
                name VARCHAR(190) DEFAULT NULL,
                last_activity DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_4CF4F1B6974A4786 (wa_id),
                INDEX contact_activity (last_activity),
                INDEX contact_created (created_at),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE whats_app_message (
                id INT AUTO_INCREMENT NOT NULL,
                wa_id VARCHAR(255) DEFAULT NULL,
                request_key VARCHAR(36) DEFAULT NULL,
                direction VARCHAR(12) NOT NULL,
                type VARCHAR(48) NOT NULL,
                body LONGTEXT DEFAULT NULL,
                media JSON DEFAULT NULL,
                status VARCHAR(20) NOT NULL,
                sent_at DATETIME DEFAULT NULL,
                received_at DATETIME DEFAULT NULL,
                delivered_at DATETIME DEFAULT NULL,
                read_at DATETIME DEFAULT NULL,
                error_code VARCHAR(40) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                conversation_id INT NOT NULL,
                UNIQUE INDEX UNIQ_B62B27F1974A4786 (wa_id),
                UNIQUE INDEX UNIQ_B62B27F147BAEAE5 (request_key),
                INDEX message_history (conversation_id, id),
                INDEX message_date (created_at, direction),
                INDEX message_chat_date (
                    conversation_id, direction, created_at
                ),
                INDEX IDX_B62B27F19AC0396 (conversation_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE messenger_messages (
                id BIGINT AUTO_INCREMENT NOT NULL,
                body LONGTEXT NOT NULL,
                headers LONGTEXT NOT NULL,
                queue_name VARCHAR(190) NOT NULL,
                created_at DATETIME NOT NULL,
                available_at DATETIME NOT NULL,
                delivered_at DATETIME DEFAULT NULL,
                INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (
                    queue_name, available_at, delivered_at,
                    id
                ),
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                audit_log
            ADD
                CONSTRAINT FK_F6E1C0F510DAF24A FOREIGN KEY (actor_id) REFERENCES app_user (id) ON DELETE
            SET
                NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                conversation
            ADD
                CONSTRAINT FK_8A8E26E9E7A1254A FOREIGN KEY (contact_id) REFERENCES whats_app_contact (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                conversation
            ADD
                CONSTRAINT FK_8A8E26E959EC7D60 FOREIGN KEY (assignee_id) REFERENCES app_user (id) ON DELETE
            SET
                NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                conversation_note
            ADD
                CONSTRAINT FK_18C299089AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                conversation_note
            ADD
                CONSTRAINT FK_18C29908F675F31B FOREIGN KEY (author_id) REFERENCES app_user (id) ON DELETE
            SET
                NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                webhook_attempt
            ADD
                CONSTRAINT FK_36715CFE71F7E88B FOREIGN KEY (event_id) REFERENCES webhook_event (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                whats_app_message
            ADD
                CONSTRAINT FK_B62B27F19AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audit_log DROP FOREIGN KEY FK_F6E1C0F510DAF24A');
        $this->addSql('ALTER TABLE conversation DROP FOREIGN KEY FK_8A8E26E9E7A1254A');
        $this->addSql('ALTER TABLE conversation DROP FOREIGN KEY FK_8A8E26E959EC7D60');
        $this->addSql('ALTER TABLE conversation_note DROP FOREIGN KEY FK_18C299089AC0396');
        $this->addSql('ALTER TABLE conversation_note DROP FOREIGN KEY FK_18C29908F675F31B');
        $this->addSql('ALTER TABLE webhook_attempt DROP FOREIGN KEY FK_36715CFE71F7E88B');
        $this->addSql('ALTER TABLE whats_app_message DROP FOREIGN KEY FK_B62B27F19AC0396');
        $this->addSql('DROP TABLE api_request_log');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE application_setting');
        $this->addSql('DROP TABLE audit_log');
        $this->addSql('DROP TABLE conversation');
        $this->addSql('DROP TABLE conversation_note');
        $this->addSql('DROP TABLE delivery_receipt');
        $this->addSql('DROP TABLE webhook_attempt');
        $this->addSql('DROP TABLE webhook_event');
        $this->addSql('DROP TABLE whats_app_contact');
        $this->addSql('DROP TABLE whats_app_message');
        $this->addSql('DROP TABLE messenger_messages');
    }
}
