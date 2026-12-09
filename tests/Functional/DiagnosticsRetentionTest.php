<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Maintenance\DiagnosticsRetention;
use App\Tests\Support\FrozenClock;
use App\Tests\Support\RollbackKernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DiagnosticsRetentionTest extends RollbackKernelTestCase
{
    public function testItPurgesOnlyOperationalHistoryOlderThanTheWindowAndKeepsReadingData(): void
    {
        $user = $this->user('diagnostics');
        $feed = $this->feed('diagnostics');
        $subscription = $this->subscribe($user, $feed);
        $article = $this->article($feed);
        $this->em->flush();
        $old = '2026-08-01 00:00:00';
        $recent = '2026-12-01 00:00:00';
        $oldRun = Uuid::v7()->toBinary();
        $recentRun = Uuid::v7()->toBinary();
        foreach ([$oldRun => $old, $recentRun => $recent] as $run => $createdAt) {
            $this->db->insert('feed_sync_run', ['id' => $run, 'created_at' => $createdAt]);
            $this->db->insert('feed_sync_run_entry', ['run_id' => $run, 'feed_id' => $feed->getId()->toBinary(), 'status' => 'collected']);
        }
        $this->db->insert('notification_pending', ['subscription_id' => $subscription->getId()->toBinary(), 'event_id' => Uuid::v7()->toBinary(), 'article_count' => 1, 'created_at' => $old]);
        $this->db->insert('notification_pending', ['subscription_id' => $subscription->getId()->toBinary(), 'event_id' => Uuid::v7()->toBinary(), 'article_count' => 1, 'created_at' => $recent]);
        $this->db->insert('first_read_event', ['id' => Uuid::v7()->toBinary(), 'user_id' => $user->getId()->toBinary(), 'feed_id' => $feed->getId()->toBinary(), 'article_identity_hash' => $article->getIdentityHash(), 'first_read_at' => $old]);

        $deleted = (new DiagnosticsRetention($this->db, 90, new FrozenClock(new \DateTimeImmutable('2026-12-09 12:00:00 UTC'))))->purge(10, 5);

        // The purge is table-wide: other expired rows of a shared test database may add to these counts.
        self::assertGreaterThanOrEqual(1, $deleted['feed_sync_run']);
        self::assertGreaterThanOrEqual(1, $deleted['notification_pending']);
        self::assertSame(['feed_sync_run', 'feed_incident_occurrence', 'notification_pending'], array_keys($deleted));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM feed_sync_run WHERE id IN (?, ?)', [$oldRun, $recentRun]));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM feed_sync_run_entry WHERE run_id = ?', [$oldRun]), 'entries cascade with their run');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM feed_sync_run_entry WHERE run_id = ?', [$recentRun]));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM notification_pending WHERE subscription_id = ?', [$subscription->getId()->toBinary()]));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM first_read_event WHERE user_id = ?', [$user->getId()->toBinary()]), 'first_read_event is never purged');
    }

    public function testItWorksThroughBatchesAndRejectsInvalidSettings(): void
    {
        $feed = $this->feed('batches');
        $this->em->flush();
        for ($i = 0; $i < 25; ++$i) {
            $this->db->insert('feed_sync_run', ['id' => Uuid::v7()->toBinary(), 'created_at' => '2020-01-01 00:00:00']);
        }
        $retention = new DiagnosticsRetention($this->db, 90, new FrozenClock(new \DateTimeImmutable('2026-12-09 12:00:00 UTC')));

        self::assertGreaterThanOrEqual(25, $retention->purge(10, 5)['feed_sync_run']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM feed_sync_run WHERE created_at < ?', ['2026-09-01 00:00:00']));

        $this->expectException(\InvalidArgumentException::class);
        $retention->purge(0);
    }
}
