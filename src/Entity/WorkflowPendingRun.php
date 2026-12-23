<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WorkflowPendingRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A run of an event-driven workflow that waits for its delay (WorkflowDelay): the event took
 * place, the conditions and the action follow once it is due, in the cron command
 * workflow:process-scheduled. One per workflow and entity; deleted when it runs or is
 * cancelled.
 */
#[ORM\Entity(repositoryClass: WorkflowPendingRunRepository::class)]
#[ORM\Table(name: 'workflow_pending_runs')]
#[ORM\UniqueConstraint(name: 'uniq_wfpending_workflow_entity', columns: ['workflow_id', 'entity_class', 'entity_id'])]
#[ORM\Index(name: 'idx_wfpending_due_at', columns: ['due_at'])]
class WorkflowPendingRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Workflow::class)]
    #[ORM\JoinColumn(name: 'workflow_id', nullable: false, onDelete: 'CASCADE')]
    private Workflow $workflow;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $entityClass;

    #[ORM\Column(type: Types::INTEGER)]
    private int $entityId;

    /**
     * The event's context, entities kept as references (WorkflowPendingRunService).
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $context;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dueAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Who caused the event; the run takes place in their name (app.user in mails). */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'triggered_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $triggeredBy;

    /** @param array<string, mixed> $context */
    public function __construct(Workflow $workflow, string $entityClass, int $entityId, array $context, \DateTimeImmutable $dueAt, ?User $triggeredBy)
    {
        $this->workflow = $workflow;
        $this->entityClass = $entityClass;
        $this->entityId = $entityId;
        $this->context = $context;
        $this->dueAt = $dueAt;
        $this->triggeredBy = $triggeredBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWorkflow(): Workflow
    {
        return $this->workflow;
    }

    public function getEntityClass(): string
    {
        return $this->entityClass;
    }

    public function getEntityId(): int
    {
        return $this->entityId;
    }

    /** @return array<string, mixed> */
    public function getContext(): array
    {
        return $this->context;
    }

    public function getDueAt(): \DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getTriggeredBy(): ?User
    {
        return $this->triggeredBy;
    }
}
