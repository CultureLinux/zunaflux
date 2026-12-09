<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FeedIncident;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FeedIncident> */
class FeedIncidentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FeedIncident::class);
    }

    /** @return list<FeedIncident> incidents an administrator has not acknowledged yet */
    public function findOpen(): array
    {
        return $this->findBy(['acknowledgedAt' => null]);
    }
}
