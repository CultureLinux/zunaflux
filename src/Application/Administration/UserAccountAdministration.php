<?php

declare(strict_types=1);

namespace App\Application\Administration;

use App\Application\Exception\BusinessRuleViolation;
use App\Application\Exception\UserInputError;
use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Account management by an administrator: status, role and quota changes, and account creation. */
final readonly class UserAccountAdministration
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
     * @throws BusinessRuleViolation when the change would leave no active administrator
     */
    public function update(User $user, bool $enabled, bool $admin, ?int $subscriptionLimit): void
    {
        if ($user->isAdmin() && $user->isActive() && !($enabled && $admin) && 0 === $this->users->countOtherActiveAdministrators($user)) {
            throw new BusinessRuleViolation('Impossible de désactiver ou de rétrograder le dernier administrateur actif.');
        }
        $enabled ? $user->enable() : $user->disable($this->clock->now());
        $admin ? $user->addRole('ROLE_ADMIN') : $user->removeAdminRole();
        $user->setSubscriptionLimit($subscriptionLimit);
        $this->entityManager->flush();
    }

    /**
     * An administrator may exceed the registration limit: the account is created and the caller is told.
     *
     * @return bool true when the account went beyond the registration limit
     *
     * @throws UserInputError                                              on an invalid address or password
     * @throws \Doctrine\DBAL\Exception\UniqueConstraintViolationException when the address is already registered
     */
    public function create(string $email, string $password, bool $admin): bool
    {
        $user = new User($email, $this->clock->now());
        if (null !== $violation = CredentialPolicy::passwordViolation($password)) {
            throw new UserInputError($violation);
        }
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        if ($admin) {
            $user->addRole('ROLE_ADMIN');
        }
        $limit = $this->registrationLimit->effectiveLimit();
        $beyondLimit = null !== $limit && $this->users->count([]) >= $limit;
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $beyondLimit;
    }
}
