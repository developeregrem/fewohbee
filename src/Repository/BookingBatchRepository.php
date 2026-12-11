<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BookingBatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BookingBatch>
 */
class BookingBatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookingBatch::class);
    }

    /** @return array<int, array{year: int}> */
    public function getAvailableYears(): array
    {
        return $this->createQueryBuilder('b')
            ->select('b.year')
            ->groupBy('b.year')
            ->orderBy('b.year', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /** @return WindowPage<BookingBatch> */
    public function findByFilter(int $year, int $page = 1, int $limit = 20): WindowPage
    {
        $q = $this->createQueryBuilder('b')
            ->where('b.year = :year')
            ->setParameter('year', $year)
            ->orderBy('b.month', \SortDirection::Descending)
            ->getQuery();

        return (new OffsetPaginator(fetchJoinCollection: false))
            ->paginate($q, Window::fromPageNumberAndSize(max(1, $page), $limit));
    }

    public function findByYearAndMonth(int $year, int $month): ?BookingBatch
    {
        return $this->findOneBy(['year' => $year, 'month' => $month]);
    }

    /** @return BookingBatch[] */
    public function findByYear(int $year): array
    {
        return $this->createQueryBuilder('b')
            ->where('b.year = :year')
            ->setParameter('year', $year)
            ->orderBy('b.month', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function getYoungestBatch(): ?BookingBatch
    {
        return $this->createQueryBuilder('b')
            ->orderBy('b.year', \SortDirection::Descending)
            ->addOrderBy('b.month', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
