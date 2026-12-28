<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Setup checklist of the start page. NULL means no setup is going on, so installations that exist
 * already keep their start page as it is; app:first-run begins it for new ones.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add app_settings.setup_skipped_steps (guided setup of new installations)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_settings ADD setup_skipped_steps JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_settings DROP setup_skipped_steps');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
