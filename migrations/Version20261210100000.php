<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-subscription opt-out of the zen reading mode. Existing subscriptions stay included (DEFAULT 1).
 * MariaDB 10.11: adding a column with a constant default is an instant operation.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds subscription.zen_enabled (included in the global zen mode, default true).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE subscription ADD zen_enabled TINYINT(1) DEFAULT 1 NOT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE subscription DROP zen_enabled');
    }
}
