<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/** Builds application repositories on an entity manager that is not the container's (own connection, query logger...). */
final class BoundRepositories
{
    /**
     * @template T of ServiceEntityRepository
     *
     * @param class-string<T> $repository
     *
     * @return T
     */
    public static function create(string $repository, EntityManagerInterface $entityManager): ServiceEntityRepository
    {
        $registry = new class ($entityManager) implements ManagerRegistry {
            public function __construct(private readonly EntityManagerInterface $entityManager)
            {
            }

            public function getDefaultConnectionName(): string
            {
                return 'default';
            }

            public function getConnection(?string $name = null): object
            {
                return $this->entityManager->getConnection();
            }

            public function getConnections(): array
            {
                return ['default' => $this->entityManager->getConnection()];
            }

            public function getConnectionNames(): array
            {
                return ['default' => 'default'];
            }

            public function getDefaultManagerName(): string
            {
                return 'default';
            }

            public function getManager(?string $name = null): \Doctrine\Persistence\ObjectManager
            {
                return $this->entityManager;
            }

            public function getManagers(): array
            {
                return ['default' => $this->entityManager];
            }

            public function resetManager(?string $name = null): \Doctrine\Persistence\ObjectManager
            {
                return $this->entityManager;
            }

            public function getManagerNames(): array
            {
                return ['default' => 'default'];
            }

            public function getRepository(string $persistentObject, ?string $persistentManagerName = null): \Doctrine\Persistence\ObjectRepository
            {
                return $this->entityManager->getRepository($persistentObject);
            }

            public function getManagerForClass(string $class): ?\Doctrine\Persistence\ObjectManager
            {
                return $this->entityManager;
            }
        };

        return new $repository($registry);
    }
}
