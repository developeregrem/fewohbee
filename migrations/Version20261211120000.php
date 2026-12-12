<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Removes the registration book ("Meldebuch").
 *
 * Its entries were copies of guest data taken from reservations, without signature, running
 * number or retention period, so they served no legal purpose and outlived the guests they
 * describe. The data itself stays in the guests and reservations; the signed registration form
 * remains a printout. The new check-in overview reads the live records instead.
 *
 * Deliberately destructive: the entries are deleted, and a rollback brings back the empty table
 * and the role only.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the registration book and its role';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('registration_book')) {
            $entries = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM registration_book');
            $this->warnIf($entries > 0, sprintf(
                '%d registration book entr%s will be deleted. They are copies of guest data that stays in the guests and reservations.',
                $entries,
                1 === $entries ? 'y' : 'ies'
            ));
        }

        $onlyRole = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM user_roles ur
                JOIN roles r ON r.id = ur.role_id AND r.role = 'ROLE_REGISTRATIONBOOK'
             WHERE NOT EXISTS (SELECT 1 FROM user_roles o WHERE o.user_id = ur.user_id AND o.role_id <> ur.role_id)"
        );
        $this->warnIf($onlyRole > 0, sprintf(
            '%d user(s) had the registration book as their only role and keep no access; assign them a role under Settings → Users.',
            $onlyRole
        ));

        $this->addSql("DELETE ur FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE r.role = 'ROLE_REGISTRATIONBOOK'");
        $this->addSql("DELETE FROM roles WHERE role = 'ROLE_REGISTRATIONBOOK'");
        $this->addSql('DROP TABLE IF EXISTS registration_book');
    }

    public function down(Schema $schema): void
    {
        // Structure only: the deleted entries and the users' role assignments cannot come back.
        $this->addSql('CREATE TABLE registration_book (id INT AUTO_INCREMENT NOT NULL, customer_id INT DEFAULT NULL, reservation_id INT DEFAULT NULL, number VARCHAR(10) NOT NULL, date DATETIME NOT NULL, salutation VARCHAR(20) DEFAULT NULL, firstname VARCHAR(45) DEFAULT NULL, lastname VARCHAR(45) NOT NULL, company VARCHAR(255) DEFAULT NULL, birthday DATE DEFAULT NULL, address VARCHAR(150) DEFAULT NULL, zip VARCHAR(10) DEFAULT NULL, city VARCHAR(45) DEFAULT NULL, country VARCHAR(45) DEFAULT NULL, year VARCHAR(4) NOT NULL, id_type VARCHAR(255) DEFAULT NULL, idnumber VARCHAR(255) DEFAULT NULL, INDEX IDX_4DBB4ED9395C3F3 (customer_id), INDEX IDX_4DBB4EDB83297E7 (reservation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE registration_book ADD CONSTRAINT FK_4DBB4ED9395C3F3 FOREIGN KEY (customer_id) REFERENCES customers (id)');
        $this->addSql('ALTER TABLE registration_book ADD CONSTRAINT FK_4DBB4EDB83297E7 FOREIGN KEY (reservation_id) REFERENCES reservations (id)');
        $this->addSql("INSERT INTO roles (name, role) SELECT 'RegistrationBook', 'ROLE_REGISTRATIONBOOK' WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role = 'ROLE_REGISTRATIONBOOK')");
    }
}
