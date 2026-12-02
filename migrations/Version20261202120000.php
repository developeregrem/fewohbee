<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Themes of the administration interface: a default for the installation, which each user may
 * override in the profile.
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the theme of the administration interface to the application settings and to users';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE app_settings ADD theme VARCHAR(32) DEFAULT 'fewohbee' NOT NULL");
        $this->addSql('ALTER TABLE users ADD theme VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // Only the look of the interface is lost: everyone sees the theme of the older version.
        $this->addSql('ALTER TABLE users DROP theme');
        $this->addSql('ALTER TABLE app_settings DROP theme');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
