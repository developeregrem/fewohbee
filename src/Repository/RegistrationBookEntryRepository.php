<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;

/**
 * Description of RegistrationBookRepository.
 *
 * @extends EntityRepository<\App\Entity\RegistrationBookEntry>
 */
class RegistrationBookEntryRepository extends EntityRepository
{
    public function findAll(): array
    {
        return $this->findBy([], ['date' => 'ASC']);
    }

    public function getLastReservationEndDate()
    {
        $q = $this
            ->createQueryBuilder('c')
            ->select('MAX(r.endDate)')
            ->leftJoin('c.reservation', 'r')
            ->getQuery();

        return $q->getSingleScalarResult();
    }

    /** @return WindowPage<\App\Entity\RegistrationBookEntry> */
    public function findByFilter(string $search, int|string $page = 1, int $limit = 20): WindowPage
    {
        $q = $this
            ->createQueryBuilder('c')
            ->select('c, r')
            ->where('c.lastname LIKE :search or c.firstname LIKE :search or c.company LIKE :search or c.year LIKE :search')
            ->join('c.reservation', 'r')
            ->setParameter('search', '%'.$search.'%')
            ->addOrderBy('c.year', \SortDirection::Descending)
            ->addOrderBy('c.date', \SortDirection::Descending)
            ->getQuery();

        return (new OffsetPaginator(fetchJoinCollection: false))
            ->paginate($q, Window::fromPageNumberAndSize(max(1, (int) $page), $limit));
    }

    /**
     * Load all Reservations that are not in the registration book within the given period.
     *
     * @param \DateTimeInterface $start
     * @param \DateTimeInterface $end
     *
     * @return \App\Entity\Reservation[]
     */
    public function getReservationsNotInBook($start, $end)
    {
        $q = $this->createQueryBuilder('rbe')
            ->select('r')
            ->from('App\Entity\Reservation', 'r')
            ->where('r.endDate >= :start AND r.endDate <= :end')
            ->andWhere("r.id NOT IN(SELECT r2.id FROM App\Entity\RegistrationBookEntry rb "
                    ."LEFT JOIN App\Entity\Reservation r2 ON r2.id=rb.reservation "
                    .'WHERE r2.endDate >= :start AND r2.endDate <= :end)')
            ->setParameter('start', $start->format('Y-m-d'))
            ->setParameter('end', $end->format('Y-m-d'))
            ->addOrderBy('r.endDate', \SortDirection::Ascending)
            ->getQuery();

        return $q->getResult();
    }
}
