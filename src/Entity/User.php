<?php

declare(strict_types=1);

namespace App\Entity;

use App\Domain\Identity\EmailAddressNormalizer;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email_normalized', columns: ['email_normalized'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;
    #[ORM\Column(name: 'email_normalized', length: 254)]
    private string $emailNormalized;
    #[ORM\Column(name: 'password_hash', type: 'text')]
    private string $passwordHash = '';
    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $roles = ['ROLE_USER'];
    #[ORM\Column(length: 20)]
    private string $status = 'active';
    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'disabled_at', nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;
    #[ORM\Column(name: 'subscription_limit', nullable: true)]
    private ?int $subscriptionLimit = null;

    public function __construct(string $email, ?\DateTimeImmutable $now = null)
    {
        $this->id = Uuid::v7();
        $this->emailNormalized = EmailAddressNormalizer::normalize($email);
        $this->createdAt = $now ?? new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        if ('' === $this->emailNormalized) {
            throw new \LogicException('A user always has a normalised e-mail address.');
        }

        return $this->emailNormalized;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    public function eraseCredentials(): void
    {
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function setPasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    public function addRole(string $role): void
    {
        if (!in_array($role, $this->roles, true)) {
            $this->roles[] = $role;
        }
    }

    /** Replaces Symfony's default comparison so that disabling an account ends its open sessions. */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self && $this
            ->id
            ->equals($user->id) && $this
            ->emailNormalized === $user
            ->emailNormalized && $this
            ->passwordHash === $user
            ->passwordHash && $this
            ->getRoles() === $user
            ->getRoles() && $this
            ->isActive() === $user
            ->isActive();
    }

    public function isActive(): bool
    {
        return 'active' === $this->status;
    }

    public function disable(?\DateTimeImmutable $now = null): void
    {
        $this->status = 'disabled';
        $this->disabledAt = $now ?? new \DateTimeImmutable();
    }

    public function enable(): void
    {
        $this->status = 'active';
        $this->disabledAt = null;
    }

    public function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function removeAdminRole(): void
    {
        $this->roles = array_values(array_filter($this->roles, static fn (string $role): bool => 'ROLE_ADMIN' !== $role));
    }

    public function setSubscriptionLimit(?int $limit): void
    {
        if (null !== $limit && $limit < 1) {
            throw new \App\Application\Exception\UserInputError('La limite doit être positive.');
        }
        $this->subscriptionLimit = $limit;
    }

    public function getSubscriptionLimit(): ?int
    {
        return $this->subscriptionLimit;
    }
}
