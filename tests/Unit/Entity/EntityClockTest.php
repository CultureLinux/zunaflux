<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Domain\Feed\ParsedFeedItem;
use App\Entity\Article;
use App\Entity\Feed;
use App\Entity\FeedIncident;
use App\Entity\PushExpiredNotice;
use App\Entity\PushSubscription;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

/** Entities take the instant from the caller (a Clock in the services) and only fall back on "now" when none is given. */
final class EntityClockTest extends TestCase
{
    private const INSTANT = '2026-01-15 10:30:00';

    public function testAnArticleRecordsTheGivenCollectionInstant(): void
    {
        $at = new \DateTimeImmutable(self::INSTANT);
        $article = new Article(new Feed('https://example.test/feed.xml'), new ParsedFeedItem('id-1', 'Titre', 'https://example.test/1', null, null, null), null, $at);

        self::assertEquals($at, $article->getCollectedAt());
    }

    public function testAnIncidentUsesTheGivenInstantForItsLifecycle(): void
    {
        $opened = new \DateTimeImmutable(self::INSTANT);
        $later = $opened->modify('+2 hours');
        $incident = new FeedIncident(new Feed('https://example.test/feed.xml'), new \RuntimeException('boom'), $opened);
        self::assertEquals($opened, $incident->getLastOccurredAt());

        $incident->report(new \RuntimeException('again'), $later);
        self::assertEquals($later, $incident->getLastOccurredAt());

        $incident->acknowledge($later->modify('+1 hour'));
        self::assertEquals($later->modify('+1 hour'), $incident->getAcknowledgedAt());
    }

    public function testAnAccountIsDisabledAndAPushResultRecordedAtTheGivenInstant(): void
    {
        $at = new \DateTimeImmutable(self::INSTANT);
        $user = new User('reader@example.test', $at);
        $user->disable($at->modify('+1 day'));
        $device = new PushSubscription($user, 'https://push.example.test/endpoint', 'key', 'secret');
        $device->recordResult('failed', $at);
        $notice = new PushExpiredNotice($device, $at);

        self::assertEquals($at, $device->getLastResultAt());
        self::assertEquals($at, $notice->getExpiredAt());
        self::assertFalse($user->isActive());
    }

    public function testWithoutAnInstantTheCurrentTimeIsUsed(): void
    {
        $before = new \DateTimeImmutable();
        $article = new Article(new Feed('https://example.test/feed.xml'), new ParsedFeedItem('id-2', 'Titre', null, null, null, null));

        self::assertGreaterThanOrEqual($before, $article->getCollectedAt());
    }
}
