<?php

declare(strict_types=1);

namespace App\Application\Subscription;

use App\Entity\Category;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/** Removes subscriptions together with the reading states the account kept on their articles. */
final readonly class SubscriptionRemoval
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private readonly SubscriptionRepository $subscriptions,
    ) {
    }

    private const BATCH_SIZE = 1000;

    public function remove(Subscription $subscription): void
    {
        $this->deleteStatesInBatches($subscription);
        $this->entityManager->wrapInTransaction(function () use ($subscription): void {
            $this->deleteStates($subscription);
            $this->entityManager->remove($subscription);
            $this->entityManager->flush();
        });
    }

    /** Removes a category and every subscription filed under it. */
    public function removeCategory(User $user, Category $category): void
    {
        $subscriptions = $this->subscriptions->findBy(['user' => $user, 'category' => $category]);
        foreach ($subscriptions as $subscription) {
            $this->deleteStatesInBatches($subscription);
        }
        $this->entityManager->wrapInTransaction(function () use ($subscriptions, $category): void {
            foreach ($subscriptions as $subscription) {
                $this->deleteStates($subscription);
                $this->entityManager->remove($subscription);
            }
            $this->entityManager->remove($category);
            $this->entityManager->flush();
        });
    }

    /**
     * Bulk of the work, one short transaction per batch: a feed with a long history never holds one huge lock.
     * An interruption leaves the subscription in place without part of its read states, and a retry resumes.
     */
    private function deleteStatesInBatches(Subscription $subscription): void
    {
        $connection = $this->entityManager->getConnection();
        $parameters = [$subscription->getUser()->getId()->toBinary(), $subscription->getFeed()->getId()->toBinary()];
        do {
            $ids = $connection->fetchFirstColumn(
                'SELECT st.id FROM article_state st INNER JOIN article a ON a.id = st.article_id WHERE st.user_id = ? AND a.feed_id = ? LIMIT '.self::BATCH_SIZE,
                $parameters,
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ([] !== $ids) {
                $connection->executeStatement('DELETE FROM article_state WHERE id IN (?)', [$ids], [ArrayParameterType::BINARY]);
            }
        } while (self::BATCH_SIZE === count($ids));
    }

    /** Whatever arrived since the batches (a read in the meantime) goes with the subscription, atomically. */
    private function deleteStates(Subscription $subscription): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'DELETE article_state FROM article_state INNER JOIN article ON article.id = article_state.article_id'
            .' WHERE article_state.user_id = ? AND article.feed_id = ?',
            [$subscription->getUser()->getId()->toBinary(), $subscription->getFeed()->getId()->toBinary()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }
}
