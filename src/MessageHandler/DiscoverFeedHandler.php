<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Domain\Feed\PageFetcherInterface;
use App\Domain\Feed\FeedDiscovery;
use App\Message\DiscoverFeedMessage;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DiscoverFeedHandler
{
    public function __construct(private PageFetcherInterface $fetcher, private FeedDiscovery $discovery, private CacheItemPoolInterface $cache, private LoggerInterface $logger)
    {
    }

    public function __invoke(DiscoverFeedMessage $message): void
    {
        $item = $this->cache->getItem($message->key);
        if (!$item->isHit()) {
            return;
        }
        try {
            $page = $this->fetcher->fetch($message->url);
            $result = ['status' => 'complete', 'feeds' => $this->discovery->find($page['body'], $page['url'])];
        } catch (\Throwable $error) {
            // A refused address or an unreachable site is routine; only the class is kept.
            $this->logger->info('Feed discovery failed.', ['exception' => $error::class]);
            $result = ['status' => 'error', 'feeds' => []];
        }
        $item->set($result)->expiresAfter(1800);
        $this->cache->save($item);
    }
}
