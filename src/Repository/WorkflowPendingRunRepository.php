<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\Workflow;
use App\Entity\WorkflowPendingRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WorkflowPendingRun>
 */
class WorkflowPendingRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkflowPendingRun::class);
    }

    /**
     * The runs due at $now, the longest overdue first.
     *
     * @return list<WorkflowPendingRun>
     */
    public function findDue(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<WorkflowPendingRun> $runs */
        $runs = $this->createQueryBuilder('r')
            ->addSelect('w')
            ->join('r.workflow', 'w')
            ->where('r.dueAt <= :now')
            ->setParameter('now', $now)
            ->orderBy('r.dueAt', \SortDirection::Ascending)
            ->addOrderBy('r.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $runs;
    }

    /**
     * The runs of a workflow still to come, the next first.
     *
     * @return list<WorkflowPendingRun>
     */
    public function findByWorkflow(Workflow $workflow): array
    {
        return array_values($this->findBy(['workflow' => $workflow], ['dueAt' => 'ASC', 'id' => 'ASC']));
    }

    /**
     * Keeps a run unless one for the workflow and entity waits already. Written directly, so that
     * the caller's pending changes are not flushed along with it (events may come before their
     * flush). It looks before it inserts, as an insert that finds the row would still use up an
     * auto-increment value; a parallel request that was first leaves its row.
     *
     * @param array<string, mixed> $context references only (WorkflowPendingRunService)
     */
    public function add(Workflow $workflow, string $entityClass, int $entityId, array $context, \DateTimeImmutable $dueAt, ?User $triggeredBy): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $exists = $connection->fetchOne(
            'SELECT 1 FROM workflow_pending_runs WHERE workflow_id = ? AND entity_class = ? AND entity_id = ?',
            [$workflow->getId(), $entityClass, $entityId],
        );
        if (false !== $exists) {
            return;
        }

        try {
            $connection->insert('workflow_pending_runs', [
                'workflow_id' => $workflow->getId(),
                'triggered_by_id' => $triggeredBy?->getId(),
                'entity_class' => $entityClass,
                'entity_id' => $entityId,
                'context' => $context,
                'due_at' => $dueAt,
                'created_at' => new \DateTimeImmutable(),
            ], ['context' => Types::JSON, 'due_at' => Types::DATETIME_IMMUTABLE, 'created_at' => Types::DATETIME_IMMUTABLE]);
        } catch (UniqueConstraintViolationException) {
            // A parallel event for the same record was first; its run counts
        }
    }

    /**
     * Takes the run off the list for the one cron pass that removes it: false when another pass
     * (or a cancellation) was first, so that it never runs twice.
     */
    public function claim(WorkflowPendingRun $run): bool
    {
        $deleted = $this->getEntityManager()->getConnection()
            ->executeStatement('DELETE FROM workflow_pending_runs WHERE id = ?', [$run->getId()]);
        $this->getEntityManager()->detach($run);

        return 1 === $deleted;
    }
}
