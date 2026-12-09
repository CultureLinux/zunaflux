<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Feed;

use App\Application\Feed\CollectFeed;
use App\Application\Feed\FeedCollectionInProgress;
use App\Application\Notification\NotificationOutbox;
use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Domain\Feed\FeedFetcherInterface;
use App\Domain\Feed\FeedParser;
use App\Domain\Feed\FetchedFeed;
use App\Entity\Article;
use App\Entity\Feed;
use App\Tests\Support\FrozenClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CollectFeedNotModifiedTest extends TestCase
{
    public function testANotModifiedResponseWithoutValidatorsKeepsTheStoredOnes(): void
    {
        $feed = new Feed('https://example.test/feed');
        $feed->recordFetchValidators('"v1"', 'Wed, 18 Nov 2026 10:00:00 GMT');

        $collected = $this->collector($feed, new FetchedFeed(304, null, null, null, 'https://example.test/feed'), true);

        self::assertSame(0, $collected->collect($feed));
        self::assertSame('"v1"', $feed->getEtag());
        self::assertSame('Wed, 18 Nov 2026 10:00:00 GMT', $feed->getLastModified());
    }

    public function testANotModifiedResponseCanRefreshTheValidators(): void
    {
        $feed = new Feed('https://example.test/feed');
        $feed->recordFetchValidators('"v1"', null);

        $this->collector($feed, new FetchedFeed(304, null, '"v2"', null, 'https://example.test/feed'), true)->collect($feed);

        self::assertSame('"v2"', $feed->getEtag());
    }

    public function testAFullResponseReplacesTheValidatorsEvenWithNull(): void
    {
        $feed = new Feed('https://example.test/feed');
        $feed->recordFetchValidators('"v1"', 'old');

        $this->collector($feed, new FetchedFeed(200, '<rss version="2.0"><channel><title>T</title></channel></rss>', null, null, 'https://example.test/feed'), true)->collect($feed);

        self::assertNull($feed->getEtag());
        self::assertNull($feed->getLastModified());
    }

    public function testACollectionAlreadyRunningIsRefusedBeforeAnyNetworkCall(): void
    {
        $feed = new Feed('https://example.test/feed');
        $fetcher = new class () implements FeedFetcherInterface {
            public int $calls = 0;

            public function fetch(string $url, ?string $etag = null, ?string $lastModified = null): FetchedFeed
            {
                ++$this->calls;

                return new FetchedFeed(304, null, null, null, $url);
            }
        };

        try {
            $this->collector($feed, null, false, $fetcher)->collect($feed);
            self::fail('A held lock must refuse the collection.');
        } catch (FeedCollectionInProgress) {
            self::assertSame(0, $fetcher->calls);
        }
    }

    public function testAPermanentRedirectMovesTheFeedWhenTheNewAddressIsFree(): void
    {
        $feed = new Feed('http://example.test/feed');
        $moved = new FetchedFeed(200, '<rss version="2.0"><channel><title>T</title></channel></rss>', '"new"', null, 'https://example.test/feed', true);

        $this->collector($feed, $moved, true)->collect($feed);

        self::assertSame('https://example.test/feed', $feed->getCanonicalUrl());
        self::assertSame('"new"', $feed->getEtag());
    }

    public function testAPermanentRedirectToAnAddressAnotherFeedOwnsKeepsTheOldAddressAndStillCollects(): void
    {
        $feed = new Feed('http://example.test/feed');
        $moved = new FetchedFeed(200, '<rss version="2.0"><channel><title>T</title></channel></rss>', null, null, 'https://example.test/feed', true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $this->collector($feed, $moved, true, takenElsewhere: 1, logger: $logger)->collect($feed);

        self::assertSame('http://example.test/feed', $feed->getCanonicalUrl());
        self::assertSame(0, $feed->getFailureCount());
    }

    public function testATemporaryRedirectNeverMovesTheFeed(): void
    {
        $feed = new Feed('http://example.test/feed');
        $temporary = new FetchedFeed(200, '<rss version="2.0"><channel><title>T</title></channel></rss>', null, null, 'https://example.test/feed');

        $this->collector($feed, $temporary, true)->collect($feed);

        self::assertSame('http://example.test/feed', $feed->getCanonicalUrl());
    }

    public function testAFeedIsDueAgainOnlyAfterTheCollectionIntervalMinusItsMargin(): void
    {
        $feed = new Feed('https://example.test/feed');
        $clock = new FrozenClock(new \DateTimeImmutable('2026-12-09 12:00:00'));

        $this->collector($feed, new FetchedFeed(304, null, null, null, 'https://example.test/feed'), true, interval: 900, clock: $clock)->collect($feed);

        self::assertFalse($feed->isCollectionDue(new \DateTimeImmutable('2026-12-09 12:13:29')));
        self::assertTrue($feed->isCollectionDue(new \DateTimeImmutable('2026-12-09 12:13:30')));
    }

    public function testNewArticlesRecordWhetherTheirBodyCarriesAnImage(): void
    {
        $feed = new Feed('https://example.test/feed');
        $xml = '<rss version="2.0"><channel><title>T</title>'
            .'<item><guid>a</guid><title>With</title><description>&lt;img src="https://example.test/a.jpg"&gt;</description></item>'
            .'<item><guid>b</guid><title>Without</title><description>&lt;p&gt;text&lt;/p&gt;</description></item>'
            .'</channel></rss>';
        $persisted = [];

        $this->collector($feed, new FetchedFeed(200, $xml, null, null, 'https://example.test/feed'), true, persisted: $persisted)->collect($feed);

        $flags = [];
        foreach ($persisted as $article) {
            $flags[$article->getTitle()] = $article->hasImage();
        }
        self::assertSame(['With' => true, 'Without' => false], $flags);
    }

    /**
     * @param list<Article> $persisted
     */
    private function collector(Feed $feed, ?FetchedFeed $response, bool $lockAcquired, ?FeedFetcherInterface $fetcher = null, int $takenElsewhere = 0, int $interval = 0, ?Clock $clock = null, ?LoggerInterface $logger = null, array &$persisted = []): CollectFeed
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static fn (string $sql): int => str_contains($sql, 'GET_LOCK') ? ($lockAcquired ? 1 : 0) : $takenElsewhere);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            if ($entity instanceof Article) {
                $persisted[] = $entity;
            }
        });
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback): mixed => $callback($entityManager));

        $fetcher ??= new class ($response) implements FeedFetcherInterface {
            public function __construct(private readonly ?FetchedFeed $response)
            {
            }

            public function fetch(string $url, ?string $etag = null, ?string $lastModified = null): FetchedFeed
            {
                return $this->response ?? throw new \LogicException('No response configured.');
            }
        };

        return new CollectFeed($entityManager, $fetcher, new FeedParser(), new NotificationOutbox($connection), $clock ?? new SystemClock(), $interval, logger: $logger ?? new NullLogger());
    }
}
