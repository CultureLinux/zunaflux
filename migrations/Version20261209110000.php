<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aligns the database with the ORM mapping so that doctrine:schema:validate passes (lot 12, 4.6):
 * the legacy "(DC2Type:...)" column comments, which DBAL 4 no longer uses, are dropped and the
 * Messenger index takes the name Doctrine expects. Metadata only: NOCOPY makes the statement fail
 * instead of rebuilding a table.
 */
final class Version20261209110000 extends AbstractMigration
{
    private const MESSENGER_INDEX_OLD = 'idx_75ea56e0fb7336f0e3bd61ce16ba31db';
    private const MESSENGER_INDEX_NEW = 'IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750';

    private const UP = [
        'ALTER TABLE app_user CHANGE id id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE disabled_at disabled_at DATETIME DEFAULT NULL',
        'ALTER TABLE feed CHANGE id id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL',
        'ALTER TABLE category CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL',
        'ALTER TABLE subscription CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE feed_id feed_id BINARY(16) NOT NULL, CHANGE category_id category_id BINARY(16) DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL',
        'ALTER TABLE article_state CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE article_id article_id BINARY(16) NOT NULL, CHANGE read_at read_at DATETIME DEFAULT NULL, CHANGE updated_at updated_at DATETIME NOT NULL',
        'ALTER TABLE saved_filter CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL',
        'ALTER TABLE feed_incident CHANGE id id BINARY(16) NOT NULL, CHANGE feed_id feed_id BINARY(16) NOT NULL',
        'ALTER TABLE reading_daily_stat CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE stat_date stat_date DATE NOT NULL',
        'ALTER TABLE push_expired_notice CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE expired_at expired_at DATETIME NOT NULL',
        'ALTER TABLE feed_incident_occurrence CHANGE id id BINARY(16) NOT NULL, CHANGE incident_id incident_id BINARY(16) NOT NULL',
        'ALTER TABLE mastodon_account CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL',
        'ALTER TABLE push_subscription CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE last_result_at last_result_at DATETIME DEFAULT NULL',
        'ALTER TABLE user_preference CHANGE id id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL',
        'ALTER TABLE messenger_messages CHANGE created_at created_at DATETIME NOT NULL, CHANGE available_at available_at DATETIME NOT NULL, CHANGE delivered_at delivered_at DATETIME DEFAULT NULL',
    ];

    private const DOWN = [
        'ALTER TABLE app_user CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE created_at created_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE disabled_at disabled_at datetime DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE feed CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE created_at created_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE category CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\'',
        'ALTER TABLE subscription CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE feed_id feed_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE category_id category_id binary(16) DEFAULT NULL COMMENT \'(DC2Type:uuid)\', CHANGE created_at created_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE article_state CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE article_id article_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE read_at read_at datetime DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE updated_at updated_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE saved_filter CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE created_at created_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE updated_at updated_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE feed_incident CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE feed_id feed_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\'',
        'ALTER TABLE reading_daily_stat CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE stat_date stat_date date NOT NULL COMMENT \'(DC2Type:date_immutable)\'',
        'ALTER TABLE push_expired_notice CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE expired_at expired_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE feed_incident_occurrence CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE incident_id incident_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\'',
        'ALTER TABLE mastodon_account CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE updated_at updated_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE push_subscription CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE last_result_at last_result_at datetime DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
        'ALTER TABLE user_preference CHANGE id id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE user_id user_id binary(16) NOT NULL COMMENT \'(DC2Type:uuid)\'',
        'ALTER TABLE messenger_messages CHANGE created_at created_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE available_at available_at datetime NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE delivered_at delivered_at datetime DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'',
    ];

    public function getDescription(): string
    {
        return 'Drops legacy DC2Type column comments and renames the Messenger index (schema validation).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::UP as $statement) {
            $this->addSql($statement.', ALGORITHM=NOCOPY, LOCK=NONE');
        }
        // Databases created by Messenger's own setup already carry the long name: rename only the truncated one.
        if ($this->messengerIndexExists(self::MESSENGER_INDEX_OLD) && !$this->messengerIndexExists(self::MESSENGER_INDEX_NEW)) {
            $this->addSql('ALTER TABLE messenger_messages RENAME INDEX '.self::MESSENGER_INDEX_OLD.' TO '.self::MESSENGER_INDEX_NEW);
        }
    }

    public function down(Schema $schema): void
    {
        // The Messenger index name is cosmetic and not restored: databases differ on which name they had.
        foreach (self::DOWN as $statement) {
            $this->addSql($statement.', ALGORITHM=NOCOPY, LOCK=NONE');
        }
    }

    private function messengerIndexExists(string $name): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messenger_messages' AND INDEX_NAME = ? LIMIT 1",
            [$name],
        );
    }
}
