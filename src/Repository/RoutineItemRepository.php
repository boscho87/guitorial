<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RoutineItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RoutineItem>
 */
class RoutineItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoutineItem::class);
    }

    /**
     * @return array<int, true> ids of exercises that sit in at least one routine, any visitor
     */
    public function exerciseIdsInAnyRoutine(): array
    {
        $ids = $this->createQueryBuilder('ri')
            ->select('DISTINCT IDENTITY(ri.exercise) AS exerciseId')
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys(array_map('intval', $ids), true);
    }
}
