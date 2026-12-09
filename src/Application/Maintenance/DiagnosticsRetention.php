<?php

declare(strict_types=1);

namespace App\Application\Maintenance;

use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Drops operational history older than the retention window: synchronisation runs (their entries cascade),
 * incident occurrences and notification events still queued. Never touches reading data:
 * first_read_event keeps its role of guard against recounting first reads.
 */
final readonly class DiagnosticsRetention
{
    /** @var array<string, string> table => timestamp column */
    private const TABLES = [
        'feed_sync_run' => 'created_at',
        'feed_incident_occurrence' => 'occurred_at',
        'notification_pending' => 'created_at',
    ];

    public function __construct(private Connection $connection, private int $retentionDays = 90, private Clock $clock = new SystemClock())
    {
        if ($retentionDays < 1) {
            throw new \InvalidArgumentException('La durée de rétention doit être positive.');
        }
    }

    /**
     * @return array<string, int> rows deleted per table
     */
    public function purge(int $batchSize = 1000, int $maxSeconds = 60): array
    {
        if ($batchSize < 1 || $batchSize > 10000) {
            throw new \InvalidArgumentException('La taille de lot doit être comprise entre 1 et 10000.');
        }
        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $this->retentionDays));
        $deadline = $this->clock->now()->getTimestamp() + max(0, $maxSeconds);
        $deleted = array_fill_keys(array_keys(self::TABLES), 0);
        foreach (self::TABLES as $table => $column) {
            do {
                // Identifiers come from the constant above, never from input.
                $count = (int) $this->connection->executeStatement(
                    sprintf('DELETE FROM %s WHERE %s < ? LIMIT %d', $table, $column, $batchSize),
                    [$cutoff],
                    [Types::DATETIME_IMMUTABLE],
                );
                $deleted[$table] += $count;
            } while ($count === $batchSize && $this->clock->now()->getTimestamp() < $deadline);
        }

        return $deleted;
    }
}
