<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Appartment;
use App\Entity\Price;
use App\Entity\RoomCategory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RoomCategory>
 */
class RoomCategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoomCategory::class);
    }

    /**
     * Categories whose rooms can be reserved, but for which no active room price exists.
     *
     * @return list<RoomCategory>
     */
    public function findWithRoomsButWithoutPrice(): array
    {
        return $this->createQueryBuilder('rc')
            ->where('EXISTS (SELECT room.id FROM '.Appartment::class.' room WHERE room.roomCategory = rc AND room.active = true)')
            ->andWhere('NOT EXISTS (SELECT price.id FROM '.Price::class.' price WHERE price.type = 2 AND price.active = true AND rc MEMBER OF price.roomCategories)')
            ->orderBy('rc.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}
