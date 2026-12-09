<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\UserPreference;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<UserPreference> */
class UserPreferenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserPreference::class);
    }

    /** The account's preferences; a new, persisted (not yet flushed) set of defaults when it has none. */
    public function forUser(User $user): UserPreference
    {
        $preference = $this->findOneBy(['user' => $user]);
        if (!$preference instanceof UserPreference) {
            $preference = new UserPreference($user);
            $this->getEntityManager()->persist($preference);
        }

        return $preference;
    }
}
