<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Same normalisation as Version20261209110000 for the article table, which that migration skipped:
 * the legacy "(DC2Type:...)" column comments are dropped. Metadata only: NOCOPY makes the statement
 * fail instead of rebuilding the table (the table carries a FULLTEXT index).
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drops the legacy DC2Type column comments of the article table (schema validation).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article CHANGE id id BINARY(16) NOT NULL, CHANGE feed_id feed_id BINARY(16) NOT NULL, CHANGE published_at published_at DATETIME DEFAULT NULL, CHANGE collected_at collected_at DATETIME NOT NULL, ALGORITHM=NOCOPY, LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE article CHANGE id id binary(16) NOT NULL COMMENT '(DC2Type:uuid)', CHANGE feed_id feed_id binary(16) NOT NULL COMMENT '(DC2Type:uuid)', CHANGE published_at published_at datetime DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', CHANGE collected_at collected_at datetime NOT NULL COMMENT '(DC2Type:datetime_immutable)', ALGORITHM=NOCOPY, LOCK=NONE");
    }
}
