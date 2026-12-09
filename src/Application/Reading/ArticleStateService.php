<?php

declare(strict_types=1);

namespace App\Application\Reading;

use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Entity\Article;
use App\Entity\ArticleState;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\ArticleStateRepository;
use App\Repository\SubscriptionRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ArticleStateService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private readonly ArticleStateRepository $articleStates,
        private readonly SubscriptionRepository $subscriptions,
        private Clock $clock = new SystemClock(),
    ) {
    }

    /** @param array{isRead?: bool, isFavorite?: bool, isSaved?: bool} $changes */
    public function update(User $user, Article $article, array $changes): ArticleState
    {
        $subscription = $this
            ->subscriptions
            ->findOneBy(['user' => $user, 'feed' => $article->getFeed(), 'enabled' => true]);
        if (!$subscription instanceof Subscription) {
            throw new \App\Application\Exception\ArticleInaccessible();
        }
        $state = $this->articleStates->findOneBy(['user' => $user, 'article' => $article]);
        if (!$state instanceof ArticleState) {
            $state = new ArticleState($user, $article);
            $this->entityManager->persist($state);
        }
        $wasRead = $state->isRead();
        if (array_key_exists('isRead', $changes)) {
            $changes['isRead'] ? $state->markRead($this->clock->now()) : $state->markUnread();
        }
        if (array_key_exists('isFavorite', $changes)) {
            $state->setFavorite($changes['isFavorite']);
        }
        if (array_key_exists('isSaved', $changes)) {
            $state->setSaved($changes['isSaved']);
        }
        $this->entityManager->wrapInTransaction(function () use ($state, $wasRead, $subscription, $user, $article): void {
            $this->entityManager->flush();
            if (!$wasRead && $state->isRead()) {
                $this->recordFirstRead($user, $article, $subscription);
            }
        });

        return $state;
    }

    /**
     * Applies unread/favorite/saved changes to several articles in two statements, without the
     * UnitOfWork: do not reuse ArticleState entities loaded before the call. Marking as read is
     * not handled here (it records first reads: see MarkSubscriptionRead::markArticles()).
     * Articles the account cannot read (unknown, or not in an enabled subscription) are ignored.
     *
     * @param list<string>                                           $articleIds article UUIDs
     * @param array{isRead?: bool, isFavorite?: bool, isSaved?: bool} $changes
     *
     * @return int number of distinct articles the account can read among the given ones
     */
    public function updateMany(User $user, array $articleIds, array $changes): int
    {
        if (true === ($changes['isRead'] ?? false)) {
            throw new \InvalidArgumentException('Marking as read goes through MarkSubscriptionRead.');
        }
        $ids = [];
        foreach ($articleIds as $id) {
            if (Uuid::isValid($id)) {
                $ids[Uuid::fromString($id)->toBinary()] = true;
            }
        }
        $ids = array_keys($ids);
        if ([] === $ids || [] === $changes) {
            return 0;
        }
        $connection = $this->entityManager->getConnection();
        $userId = $user->getId()->toBinary();
        $readable = $connection->fetchFirstColumn(
            'SELECT DISTINCT a.id FROM article a INNER JOIN subscription sub ON sub.feed_id = a.feed_id AND sub.user_id = ? AND sub.enabled = 1 WHERE a.id IN (?)',
            [$userId, $ids],
            [ParameterType::BINARY, ArrayParameterType::BINARY],
        );
        if ([] === $readable) {
            return 0;
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $insertRead = 0;
        $insertFavorite = (int) ($changes['isFavorite'] ?? 0);
        $insertSaved = (int) ($changes['isSaved'] ?? 0);
        $update = ['updated_at = VALUES(updated_at)'];
        if (array_key_exists('isRead', $changes)) {
            array_push($update, 'is_read = 0', 'read_at = NULL');
        }
        if (array_key_exists('isFavorite', $changes)) {
            $update[] = 'is_favorite = VALUES(is_favorite)';
        }
        if (array_key_exists('isSaved', $changes)) {
            $update[] = 'is_saved = VALUES(is_saved)';
        }
        $values = [];
        $params = [];
        $types = [];
        foreach ($readable as $articleId) {
            $values[] = '(?, ?, ?, ?, NULL, ?, ?, ?)';
            array_push($params, Uuid::v7()->toBinary(), $userId, $articleId, $insertRead, $insertFavorite, $insertSaved, $now);
            array_push($types, ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING);
        }
        $connection->executeStatement(
            'INSERT INTO article_state (id, user_id, article_id, is_read, read_at, is_favorite, is_saved, updated_at) VALUES '
.implode(', ', $values).' ON DUPLICATE KEY UPDATE '.implode(', ', $update),
            $params,
            $types,
        );

        return count($readable);
    }

    private function recordFirstRead(User $user, Article $article, Subscription $subscription): void
    {
        $connection = $this->entityManager->getConnection();
        $now = $this->clock->now();
        $inserted = $connection->executeStatement(
            'INSERT IGNORE INTO first_read_event (id, user_id, feed_id, article_identity_hash, first_read_at) VALUES (?, ?, ?, ?, ?)',
            [
                \Symfony\Component\Uid\Uuid::v7()->toBinary(),
                $user->getId()->toBinary(),
                $article->getFeed()->getId()->toBinary(),
                $article->getIdentityHash(),
                $now,
            ],
            [
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE,
            ],
        );
        if (0 === $inserted) {
            return;
        }
        $category = $subscription->getCategory()?->getName() ?? '';
        $connection->executeStatement(
            'INSERT INTO reading_daily_stat (id, user_id, stat_date, category_snapshot, first_reads) VALUES (?, '
.'?, ?, ?, 1) ON DUPLICATE KEY UPDATE first_reads = first_reads + 1',
            [\Symfony\Component\Uid\Uuid::v7()->toBinary(), $user->getId()->toBinary(), $now->format('Y-m-d'), $category],
            [
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\ParameterType::BINARY,
                \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::STRING,
            ],
        );
    }
}
