<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nights a room stays free before and after every reservation (#370). Existing categories keep
 * none, so nothing changes until the operator asks for it.
 */
final class Version20261226140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add room_category.buffer_nights (free nights kept between two bookings of a room)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room_category ADD buffer_nights SMALLINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room_category DROP buffer_nights');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
