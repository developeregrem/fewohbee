<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WorkflowLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WorkflowLog>
 */
class WorkflowLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkflowLog::class);
    }

    /** @return WorkflowLog[] */
    public function findRecentByWorkflow(int $workflowId, int $page = 1, int $perPage = 25): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.workflow = :workflowId')
            ->setParameter('workflowId', $workflowId)
            ->orderBy('l.executedAt', \SortDirection::Descending)
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
    }

    public function countByWorkflow(int $workflowId): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.workflow = :workflowId')
            ->setParameter('workflowId', $workflowId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function hasSuccessfulExecution(int $workflowId, string $entityClass, int $entityId): bool
    {
        $count = $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.workflow = :workflowId')
            ->andWhere('l.entityClass = :entityClass')
            ->andWhere('l.entityId = :entityId')
            ->andWhere('l.status = :status')
            ->setParameter('workflowId', $workflowId)
            ->setParameter('entityClass', $entityClass)
            ->setParameter('entityId', $entityId)
            ->setParameter('status', 'success')
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * When one of the workflows last ran successfully for each of the entities, e.g. when an
     * invitation mail went out, in one query. Entities none ran for are left out.
     *
     * @param list<int> $workflowIds
     * @param list<int> $entityIds
     *
     * @return array<int, \DateTimeImmutable> keyed by entity id
     */
    public function findLastSuccessfulExecutionsAt(array $workflowIds, string $entityClass, array $entityIds): array
    {
        if ([] === $workflowIds || [] === $entityIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('l')
            ->select('l.entityId AS entityId', 'MAX(l.executedAt) AS executedAt')
            ->where('l.workflow IN (:workflowIds)')
            ->andWhere('l.entityClass = :entityClass')
            ->andWhere('l.entityId IN (:entityIds)')
            ->andWhere('l.status = :status')
            ->groupBy('l.entityId')
            ->setParameter('workflowIds', $workflowIds)
            ->setParameter('entityClass', $entityClass)
            ->setParameter('entityIds', $entityIds)
            ->setParameter('status', 'success')
            ->getQuery()
            ->getArrayResult();

        $executedAt = [];
        foreach ($rows as $row) {
            if (\is_string($row['executedAt'])) {
                $executedAt[(int) $row['entityId']] = new \DateTimeImmutable($row['executedAt']);
            }
        }

        return $executedAt;
    }

    /**
     * Load all entity IDs that were successfully processed for a given workflow+entityClass combination.
     * Use this instead of N individual hasSuccessfulExecution() calls.
     *
     * @return array<int, true>  Keys are entity IDs for O(1) isset() lookup
     */
    public function findProcessedEntityIds(int $workflowId, string $entityClass): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('l.entityId')
            ->where('l.workflow = :workflowId')
            ->andWhere('l.entityClass = :entityClass')
            ->andWhere('l.status = :status')
            ->andWhere('l.entityId IS NOT NULL')
            ->setParameter('workflowId', $workflowId)
            ->setParameter('entityClass', $entityClass)
            ->setParameter('status', 'success')
            ->getQuery()
            ->getScalarResult();

        return array_fill_keys(array_column($rows, 'entityId'), true);
    }

    /**
     * Whether a workflow without an entity (e.g. a monthly schedule) already ran
     * successfully since the given point in time.
     *
     * findProcessedEntityIds() cannot answer this: those workflows log no entity,
     * so there is nothing to deduplicate against. Without this check every 15
     * minute cron pass of the matching day would execute them again.
     */
    public function hasEntitylessSuccessSince(int $workflowId, \DateTimeImmutable $since): bool
    {
        $count = $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.workflow = :workflowId')
            ->andWhere('l.entityId IS NULL')
            ->andWhere('l.status = :status')
            ->andWhere('l.executedAt >= :since')
            ->setParameter('workflowId', $workflowId)
            ->setParameter('status', 'success')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    public function purgeOlderThan(\DateTimeImmutable $before): int
    {
        return $this->createQueryBuilder('l')
            ->delete()
            ->where('l.executedAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
