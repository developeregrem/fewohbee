<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Delayed automations: an event-driven workflow can wait before it runs. Each waiting run is kept
 * in workflow_pending_runs until the cron command workflow:process-scheduled carries it out.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add workflow_pending_runs for delayed event-driven workflows';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE workflow_pending_runs (id INT AUTO_INCREMENT NOT NULL, workflow_id INT NOT NULL, triggered_by_id INT DEFAULT NULL, entity_class VARCHAR(255) NOT NULL, entity_id INT NOT NULL, context JSON NOT NULL, due_at DATETIME NOT NULL, created_at DATETIME NOT NULL, INDEX idx_wfpending_due_at (due_at), UNIQUE INDEX uniq_wfpending_workflow_entity (workflow_id, entity_class, entity_id), INDEX IDX_690676132C7C2CBA (workflow_id), INDEX IDX_6906761363C5923F (triggered_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE workflow_pending_runs ADD CONSTRAINT FK_690676132C7C2CBA FOREIGN KEY (workflow_id) REFERENCES workflows (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE workflow_pending_runs ADD CONSTRAINT FK_6906761363C5923F FOREIGN KEY (triggered_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE workflow_pending_runs');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
