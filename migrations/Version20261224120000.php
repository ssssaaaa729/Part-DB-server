<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261224120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add stock optimistic versions and durable Selector stock operations';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD stock_revision INT DEFAULT 1 NOT NULL, ADD stock_version INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE part_lots ADD stock_version INT DEFAULT 1 NOT NULL, ADD stock_revision INT DEFAULT 1 NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE selector_stock_operations (
                id INT AUTO_INCREMENT NOT NULL,
                actor_namespace VARCHAR(32) NOT NULL,
                operation_id VARCHAR(80) NOT NULL,
                operation_key VARCHAR(80) NOT NULL,
                request_hash VARCHAR(64) NOT NULL,
                part_id BIGINT NOT NULL,
                record_id BIGINT NOT NULL,
                direction VARCHAR(8) NOT NULL,
                quantity BIGINT NOT NULL,
                actor_token_id INT DEFAULT NULL,
                status VARCHAR(16) NOT NULL,
                code VARCHAR(32) NOT NULL,
                evidence_reference VARCHAR(100) DEFAULT NULL,
                location LONGTEXT DEFAULT NULL,
                before_amount BIGINT DEFAULT NULL,
                after_amount BIGINT DEFAULT NULL,
                confirmed_amount BIGINT DEFAULT NULL,
                target_observed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY(id),
                UNIQUE INDEX uniq_selector_stock_operation_key (actor_namespace, operation_key),
                INDEX selector_stock_operation_target_idx (part_id, record_id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE selector_stock_operations');
        $this->addSql('ALTER TABLE part_lots DROP COLUMN stock_version, DROP COLUMN stock_revision');
        $this->addSql('ALTER TABLE parts DROP COLUMN stock_version, DROP COLUMN stock_revision');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD COLUMN stock_revision INTEGER DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE parts ADD COLUMN stock_version INTEGER DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE part_lots ADD COLUMN stock_version INTEGER DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE part_lots ADD COLUMN stock_revision INTEGER DEFAULT 1 NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE selector_stock_operations (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                actor_namespace VARCHAR(32) NOT NULL,
                operation_id VARCHAR(80) NOT NULL,
                operation_key VARCHAR(80) NOT NULL,
                request_hash VARCHAR(64) NOT NULL,
                part_id INTEGER NOT NULL,
                record_id INTEGER NOT NULL,
                direction VARCHAR(8) NOT NULL,
                quantity INTEGER NOT NULL,
                actor_token_id INTEGER DEFAULT NULL,
                status VARCHAR(16) NOT NULL,
                code VARCHAR(32) NOT NULL,
                evidence_reference VARCHAR(100) DEFAULT NULL,
                location CLOB DEFAULT NULL,
                before_amount INTEGER DEFAULT NULL,
                after_amount INTEGER DEFAULT NULL,
                confirmed_amount INTEGER DEFAULT NULL,
                target_observed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_selector_stock_operation_key ON selector_stock_operations (actor_namespace, operation_key)');
        $this->addSql('CREATE INDEX selector_stock_operation_target_idx ON selector_stock_operations (part_id, record_id)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE selector_stock_operations');
        $this->addSql('ALTER TABLE part_lots DROP COLUMN stock_version, DROP COLUMN stock_revision');
        $this->addSql('ALTER TABLE parts DROP COLUMN stock_version');
        $this->addSql('ALTER TABLE parts DROP COLUMN stock_revision');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD stock_revision INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE parts ADD stock_version INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE part_lots ADD stock_version INT DEFAULT 1 NOT NULL, ADD stock_revision INT DEFAULT 1 NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE selector_stock_operations (
                id SERIAL NOT NULL,
                actor_namespace VARCHAR(32) NOT NULL,
                operation_id VARCHAR(80) NOT NULL,
                operation_key VARCHAR(80) NOT NULL,
                request_hash VARCHAR(64) NOT NULL,
                part_id BIGINT NOT NULL,
                record_id BIGINT NOT NULL,
                direction VARCHAR(8) NOT NULL,
                quantity BIGINT NOT NULL,
                actor_token_id INT DEFAULT NULL,
                status VARCHAR(16) NOT NULL,
                code VARCHAR(32) NOT NULL,
                evidence_reference VARCHAR(100) DEFAULT NULL,
                location TEXT DEFAULT NULL,
                before_amount BIGINT DEFAULT NULL,
                after_amount BIGINT DEFAULT NULL,
                confirmed_amount BIGINT DEFAULT NULL,
                target_observed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_selector_stock_operation_key ON selector_stock_operations (actor_namespace, operation_key)');
        $this->addSql('CREATE INDEX selector_stock_operation_target_idx ON selector_stock_operations (part_id, record_id)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE selector_stock_operations');
        $this->addSql('ALTER TABLE part_lots DROP COLUMN stock_version, DROP COLUMN stock_revision');
        $this->addSql('ALTER TABLE parts DROP COLUMN stock_version');
        $this->addSql('ALTER TABLE parts DROP COLUMN stock_revision');
    }
}
