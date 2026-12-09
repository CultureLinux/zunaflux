<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\Index(name: 'idx_subscription_feed', columns: ['feed_id'])]
#[ORM\Index(name: 'fk_subscription_category', columns: ['category_id'])]
#[ORM\Index(name: 'idx_subscription_user_category', columns: ['user_id', 'category_id'])]
#[ORM\UniqueConstraint(name: 'uniq_subscription_user_feed', columns: ['user_id', 'feed_id'])]
final class Subscription
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'feed_id', nullable: false, onDelete: 'CASCADE')]
    private Feed $feed;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'category_id', nullable: true, onDelete: 'SET NULL')]
    private ?Category $category = null;

    #[ORM\Column(name: 'custom_title', length: 255, nullable: true)]
    private ?string $customTitle = null;

    #[ORM\Column]
    private bool $enabled = true;

    #[ORM\Column(name: 'zen_enabled', options: ['default' => true])]
    private bool $zenEnabled = true;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, Feed $feed, ?\DateTimeImmutable $now = null)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->feed = $feed;
        $this->createdAt = $now ?? new \DateTimeImmutable();
    }

    public function getFeed(): Feed
    {
        return $this->feed;
    }

    public function changeFeed(Feed $feed): void
    {
        $this->feed = $feed;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function disable(): void
    {
        $this->enabled = false;
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    /** Whether the source feeds the global zen reading mode (a targeted zen on this source always works). */
    public function isZenEnabled(): bool
    {
        return $this->zenEnabled;
    }

    public function includeInZen(bool $included): void
    {
        $this->zenEnabled = $included;
    }

    public function rename(?string $title): void
    {
        $title = null === $title ? null : trim($title);
        if (null !== $title && '' === $title) {
            $title = null;
        }
        if (null !== $title && mb_strlen($title) > 255) {
            throw new \InvalidArgumentException('A subscription title cannot exceed 255 characters.');
        }
        $this->customTitle = $title;
    }

    public function getDisplayTitle(): string
    {
        return $this->customTitle ?? $this->feed->getTitle() ?? $this->feed->getCanonicalUrl();
    }

    public function assignCategory(?Category $category): void
    {
        if (null !== $category && !$category->getUser()->getId()->equals($this->user->getId())) {
            throw new \DomainException('A subscription category must belong to its user.');
        }

        $this->category = $category;
    }
}
