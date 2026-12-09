<?php

declare(strict_types=1);

namespace App\Application\Reading;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

/** Read/unread/favorite counters of an account, computed in SQL over its enabled subscriptions. */
final readonly class ReadingCounters
{
    private const TOTALS = 'COUNT(a.id) AS total,'
        .' COALESCE(SUM(CASE WHEN st.is_read = 1 THEN 1 ELSE 0 END), 0) AS read_count,'
        .' COALESCE(SUM(CASE WHEN st.is_read = 1 THEN 0 ELSE 1 END), 0) AS unread_count';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Counters per subscription, for the reading sidebar.
     *
     * @return array<string, array{unread: int, read: int, favorite: int, saved: int}>
     */
    public function perSubscription(User $user): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, COUNT(a.id) AS total,'
            .' COALESCE(SUM(CASE WHEN a.id IS NOT NULL AND COALESCE(st.is_read, 0) = 0 THEN 1 ELSE 0 END), 0) AS unread,'
            .' COALESCE(SUM(CASE WHEN COALESCE(st.is_favorite, 0) = 1 THEN 1 ELSE 0 END), 0) AS favorite,'
            .' COALESCE(SUM(CASE WHEN COALESCE(st.is_saved, 0) = 1 THEN 1 ELSE 0 END), 0) AS saved'
            .' FROM subscription s LEFT JOIN article a ON a.feed_id = s.feed_id'
            .' LEFT JOIN article_state st ON st.article_id = a.id AND st.user_id = s.user_id'
            .' WHERE s.user_id = ? AND s.enabled = 1 GROUP BY s.id',
            [$user->getId()->toBinary()],
            [ParameterType::BINARY],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) Uuid::fromBinary($row['id'])] = [
                'unread' => (int) $row['unread'],
                'read' => (int) $row['total'] - (int) $row['unread'],
                'favorite' => (int) $row['favorite'],
                'saved' => (int) $row['saved'],
            ];
        }

        return $counts;
    }

    /**
     * Overall, per-category and per-feed totals (the API counters endpoint). `zen_unread_count` is the unread total of the subscriptions included in the global zen mode. A single pass over the
     * articles, grouped by (category, feed); the three levels are then summed in PHP.
     *
     * @return array{all: array{total: int, read_count: int, unread_count: int, zen_unread_count: int}, categories: list<array{id: string|null, name: string|null, total: int, read_count: int, unread_count: int}>, feeds: list<array{id: string, title: string|null, url: string, total: int, read_count: int, unread_count: int}>}
     */
    public function summary(User $user): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id AS category_id, c.name AS category_name, f.id AS feed_id, f.title AS feed_title, f.canonical_url AS feed_url, '.self::TOTALS
            .', COALESCE(SUM(CASE WHEN s.zen_enabled = 1 AND COALESCE(st.is_read, 0) = 0 THEN 1 ELSE 0 END), 0) AS zen_unread_count'
            .' FROM subscription s INNER JOIN feed f ON f.id = s.feed_id LEFT JOIN category c ON c.id = s.category_id'
            .' INNER JOIN article a ON a.feed_id = s.feed_id'
            .' LEFT JOIN article_state st ON st.article_id = a.id AND st.user_id = s.user_id'
            .' WHERE s.user_id = ? AND s.enabled = 1 GROUP BY c.id, c.name, f.id, f.title, f.canonical_url',
            [$user->getId()->toBinary()],
            [ParameterType::BINARY],
        );
        $all = ['total' => 0, 'read_count' => 0, 'unread_count' => 0, 'zen_unread_count' => 0];
        $categories = [];
        $feeds = [];
        foreach ($rows as $row) {
            $counts = ['total' => (int) $row['total'], 'read_count' => (int) $row['read_count'], 'unread_count' => (int) $row['unread_count']];
            $categoryId = null === $row['category_id'] ? null : (string) Uuid::fromBinary($row['category_id']);
            $categoryKey = $categoryId ?? '';
            $categories[$categoryKey] ??= ['id' => $categoryId, 'name' => $row['category_name'], 'total' => 0, 'read_count' => 0, 'unread_count' => 0];
            $feedId = (string) Uuid::fromBinary($row['feed_id']);
            $feeds[$feedId] ??= ['id' => $feedId, 'title' => $row['feed_title'], 'url' => $row['feed_url'], 'total' => 0, 'read_count' => 0, 'unread_count' => 0];
            $all['zen_unread_count'] += (int) $row['zen_unread_count'];
            foreach ($counts as $key => $value) {
                $all[$key] += $value;
                $categories[$categoryKey][$key] += $value;
                $feeds[$feedId][$key] += $value;
            }
        }

        return ['all' => $all, 'categories' => array_values($categories), 'feeds' => array_values($feeds)];
    }
}
