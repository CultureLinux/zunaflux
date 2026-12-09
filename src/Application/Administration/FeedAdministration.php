<?php

declare(strict_types=1);

namespace App\Application\Administration;

use App\Application\Exception\BusinessRuleViolation;
use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Entity\Feed;
use App\Entity\FeedIncident;
use App\Repository\FeedIncidentRepository;
use App\Repository\SubscriptionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Feed deletion by an administrator, for every account at once. */
final readonly class FeedAdministration
{
    public const SCOPE_INCIDENT = 'incident';
    public const SCOPE_UNUSED = 'unused';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SubscriptionRepository $subscriptions,
        private FeedIncidentRepository $incidents,
        private Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * The feed is locked and the reason for deleting it checked again in the same transaction:
     * a subscription or an acknowledgement that arrived since the page was rendered wins.
     *
     * @param self::SCOPE_* $scope
     *
     * @throws BusinessRuleViolation when the reason no longer holds
     */
    public function delete(Feed $feed, string $scope): void
    {
        $this->entityManager->wrapInTransaction(function () use ($feed, $scope): void {
            $this->entityManager->lock($feed, LockMode::PESSIMISTIC_WRITE);
            if (self::SCOPE_UNUSED === $scope && $this->subscriptions->count(['feed' => $feed]) > 0) {
                throw new BusinessRuleViolation('Ce flux possède désormais un abonnement.');
            }
            if (self::SCOPE_INCIDENT === $scope && !$this->incidents->findOneBy(['feed' => $feed, 'acknowledgedAt' => null]) instanceof FeedIncident) {
                throw new BusinessRuleViolation('Cet incident n’est plus ouvert.');
            }
            $this->entityManager->remove($feed);
            $this->entityManager->flush();
        });
    }

    public function acknowledge(FeedIncident $incident): void
    {
        $incident->acknowledge($this->clock->now());
        $this->entityManager->flush();
    }
}
