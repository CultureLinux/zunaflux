<?php

declare(strict_types=1);

namespace App\Tests\Functional\Application;

use App\EventSubscriber\MessengerWorkerHeartbeatSubscriber;
use App\Message\DiscoverFeedMessage;
use App\MessageHandler\DiscoverFeedHandler;
use App\Tests\Support\RollbackKernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class WorkerAndDiscoveryTest extends RollbackKernelTestCase
{
    public function testTheHeartbeatIsRecordedAndThrottled(): void
    {
        $this->db->executeStatement("DELETE FROM messenger_worker_heartbeat WHERE name = 'async'");
        $subscriber = new MessengerWorkerHeartbeatSubscriber($this->db);

        $subscriber->record();
        $first = $this->db->fetchOne("SELECT last_seen_at FROM messenger_worker_heartbeat WHERE name = 'async'");
        $this->db->executeStatement("UPDATE messenger_worker_heartbeat SET last_seen_at = '2000-01-01 00:00:00' WHERE name = 'async'");
        $subscriber->record();

        self::assertNotFalse($first);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM messenger_worker_heartbeat WHERE name = 'async'"));
        // The second call falls within the throttle window: the stale value is not refreshed.
        self::assertSame('2000-01-01 00:00:00', $this->db->fetchOne("SELECT last_seen_at FROM messenger_worker_heartbeat WHERE name = 'async'"));
        self::assertSame([\Symfony\Component\Messenger\Event\WorkerRunningEvent::class => 'record'], MessengerWorkerHeartbeatSubscriber::getSubscribedEvents());
    }

    public function testDiscoveryIgnoresAMessageWhoseCacheEntryIsGone(): void
    {
        $cache = new ArrayAdapter();
        $handler = $this->handler($cache);

        $handler(new DiscoverFeedMessage('missing', 'https://example.test/'));

        self::assertFalse($cache->getItem('missing')->isHit());
    }

    public function testDiscoveryStoresAnErrorForAnUnsafeAddress(): void
    {
        $cache = new ArrayAdapter();
        $item = $cache->getItem('run-1');
        $cache->save($item->set(['status' => 'pending', 'feeds' => []]));

        // Loopback is refused before any request: the handler must record the failure, not throw.
        $this->handler($cache)(new DiscoverFeedMessage('run-1', 'http://127.0.0.1/feed'));

        self::assertSame(['status' => 'error', 'feeds' => []], $cache->getItem('run-1')->get());
    }

    public function testDiscoveryStoresTheFeedsFoundInAFetchedPage(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem('run-2')->set(['status' => 'pending', 'feeds' => []]));
        $fetcher = new class () implements \App\Domain\Feed\PageFetcherInterface {
            public function fetch(string $url): array
            {
                return [
                    'url' => 'https://example.test/blog/',
                    'body' => '<html><head><link rel="alternate" type="application/rss+xml" title="Blog" href="/blog/feed.xml"></head><body></body></html>',
                ];
            }
        };
        $handler = new DiscoverFeedHandler($fetcher, self::getContainer()->get(\App\Domain\Feed\FeedDiscovery::class), $cache, new \Psr\Log\NullLogger());

        $handler(new DiscoverFeedMessage('run-2', 'https://example.test/blog/'));

        $result = $cache->getItem('run-2')->get();
        self::assertSame('complete', $result['status']);
        self::assertSame([['url' => 'https://example.test/blog/feed.xml', 'title' => 'Blog']], array_map(static fn (array $feed): array => ['url' => $feed['url'], 'title' => $feed['title']], $result['feeds']));
    }

    public function testDiscoveryStoresAnErrorWhenTheFetchFails(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem('run-3')->set(['status' => 'pending', 'feeds' => []]));
        $fetcher = new class () implements \App\Domain\Feed\PageFetcherInterface {
            public function fetch(string $url): array
            {
                throw new \RuntimeException('The site did not answer.');
            }
        };
        $handler = new DiscoverFeedHandler($fetcher, self::getContainer()->get(\App\Domain\Feed\FeedDiscovery::class), $cache, new \Psr\Log\NullLogger());

        $handler(new DiscoverFeedMessage('run-3', 'https://example.test/'));

        self::assertSame(['status' => 'error', 'feeds' => []], $cache->getItem('run-3')->get());
    }

    private function handler(ArrayAdapter $cache): DiscoverFeedHandler
    {
        return new DiscoverFeedHandler(
            self::getContainer()->get(\App\Domain\Feed\PageFetcherInterface::class),
            self::getContainer()->get(\App\Domain\Feed\FeedDiscovery::class),
            $cache,
            new \Psr\Log\NullLogger(),
        );
    }
}
