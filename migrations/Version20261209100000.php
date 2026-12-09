<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the due-feed index and the nullable article.has_image flag (null until computed).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feed ADD INDEX IF NOT EXISTS idx_feed_next_collection (next_collection_at), ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE article ADD COLUMN IF NOT EXISTS has_image TINYINT(1) DEFAULT NULL, ALGORITHM=INPLACE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article DROP COLUMN IF EXISTS has_image, ALGORITHM=INPLACE');
        $this->addSql('ALTER TABLE feed DROP INDEX IF EXISTS idx_feed_next_collection');
    }
}
