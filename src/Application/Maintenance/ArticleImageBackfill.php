<?php

declare(strict_types=1);

namespace App\Application\Maintenance;

use App\Application\Reading\FeedHtmlSanitizer;
use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Fills article.has_image for articles collected before the column existed (null = not computed yet). */
final readonly class ArticleImageBackfill
{
    public function __construct(private Connection $connection, private FeedHtmlSanitizer $sanitizer, private Clock $clock = new SystemClock())
    {
    }

    /** @return int number of articles filled */
    public function run(int $batchSize = 200, int $maxSeconds = 300): int
    {
        if ($batchSize < 1 || $batchSize > 1000) {
            throw new \InvalidArgumentException('La taille de lot doit être comprise entre 1 et 1000.');
        }
        $deadline = $this->clock->now()->getTimestamp() + max(0, $maxSeconds);
        $cursor = str_repeat("\x00", 16);
        $total = 0;
        do {
            // Keyset on the primary key: rows already filled are never rescanned.
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, content, summary FROM article WHERE has_image IS NULL AND id > ? ORDER BY id ASC LIMIT '.$batchSize,
                [$cursor],
                [ParameterType::BINARY],
            );
            if ([] === $rows) {
                break;
            }
            $with = [];
            $without = [];
            foreach ($rows as $row) {
                // Same rule as the reading list: the displayed body is the content, or the summary when there is none.
                if ([] !== $this->sanitizer->imageUrls(($row['content'] ?: $row['summary']) ?: '')) {
                    $with[] = $row['id'];
                } else {
                    $without[] = $row['id'];
                }
            }
            $this->connection->transactional(function (Connection $connection) use ($with, $without): void {
                foreach ([1 => $with, 0 => $without] as $flag => $ids) {
                    if ([] !== $ids) {
                        $connection->executeStatement('UPDATE article SET has_image = ? WHERE id IN (?) AND has_image IS NULL', [$flag, $ids], [ParameterType::INTEGER, ArrayParameterType::BINARY]);
                    }
                }
            });
            $total += count($rows);
            $cursor = $rows[array_key_last($rows)]['id'];
        } while (count($rows) === $batchSize && $this->clock->now()->getTimestamp() < $deadline);

        return $total;
    }
}
