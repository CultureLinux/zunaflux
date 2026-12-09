<?php

declare(strict_types=1);

namespace App\Application\Administration;

use App\Application\Exception\AccountAlreadyExists;
use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Public self-registration. The caller has already validated the credentials with CredentialPolicy. */
final readonly class AccountRegistration
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private UserPasswordHasherInterface $hasher,
        private RegistrationLimit $registrationLimit,
        private Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * @return bool false when the registration limit was reached (checked under lock, so concurrent sign-ups cannot exceed it)
     *
     * @throws AccountAlreadyExists
     */
    public function register(string $email, string $password): bool
    {
        $user = new User($email, $this->clock->now());
        if (null !== $this->users->findOneBy(['emailNormalized' => $user->getUserIdentifier()])) {
            throw new AccountAlreadyExists();
        }
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));

        return $this->entityManager->wrapInTransaction(function () use ($user): bool {
            if ($this->registrationLimit->isFull(true)) {
                return false;
            }
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            return true;
        });
    }
}
