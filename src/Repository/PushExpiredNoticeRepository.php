<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PushExpiredNotice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PushExpiredNotice> */
class PushExpiredNoticeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PushExpiredNotice::class);
    }
}
