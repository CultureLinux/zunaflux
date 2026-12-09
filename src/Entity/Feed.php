<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'feed')]
#[ORM\UniqueConstraint(name: 'uniq_feed_canonical_url_hash', columns: ['canonical_url_hash'])]
#[ORM\Index(name: 'idx_feed_next_collection', columns: ['next_collection_at'])]
final class Feed
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'canonical_url', length: 2048)]
    private string $canonicalUrl;

    #[ORM\Column(name: 'canonical_url_hash', type: 'binary', length: 32, options: ['fixed' => true])]
    private string $canonicalUrlHash;

    #[ORM\Column(name: 'site_url', length: 2048, nullable: true)]
    private ?string $siteUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $etag = null;

    #[ORM\Column(name: 'last_modified', length: 255, nullable: true)]
    private ?string $lastModified = null;

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'last_success_at', nullable: true)] private ?\DateTimeImmutable $lastSuccessAt = null;
    #[ORM\Column(name: 'failure_count', options: ['default' => 0])] private int $failureCount = 0;
    #[ORM\Column(name: 'last_error', length: 255, nullable: true)] private ?string $lastError = null;
    #[ORM\Column(name: 'next_collection_at', nullable: true)] private ?\DateTimeImmutable $nextCollectionAt = null;

    public function __construct(string $url, ?\DateTimeImmutable $now = null)
    {
        $this->id = Uuid::v7();
        $this->canonicalUrl = self::canonicalizeUrl($url);
        $this->canonicalUrlHash = hash('sha256', $this->canonicalUrl, true);
        $this->createdAt = $now ?? new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCanonicalUrl(): string
    {
        return $this->canonicalUrl;
    }

    public function getCanonicalUrlHash(): string
    {
        return $this->canonicalUrlHash;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function refreshMetadata(?string $title, ?string $siteUrl): void
    {
        $this->title = null === $title ? null : mb_substr(trim($title), 0, 255);
        $this->siteUrl = null === $siteUrl ? null : mb_substr(trim($siteUrl), 0, 2048);
    }

    public function recordFetchValidators(?string $etag, ?string $lastModified): void
    {
        $this->etag = null === $etag ? null : mb_substr($etag, 0, 255);
        $this->lastModified = null === $lastModified ? null : mb_substr($lastModified, 0, 255);
    }

    public function getEtag(): ?string
    {
        return $this->etag;
    }

    public function getLastModified(): ?string
    {
        return $this->lastModified;
    }

    /**
     * @param int $delaySeconds wait before the next collection; 0 keeps the feed due at every pass
     */
    public function recordSuccess(?\DateTimeImmutable $now = null, int $delaySeconds = 0): void
    {
        $now ??= new \DateTimeImmutable();
        $this->lastSuccessAt = $now;
        $this->failureCount = 0;
        $this->lastError = null;
        $this->status = self::STATUS_ACTIVE;
        $this->nextCollectionAt = $delaySeconds > 0 ? $now->modify('+'.$delaySeconds.' seconds') : null;
    }

    /** The site answered "410 Gone": no automatic collection until a successful manual retry. */
    public function pause(): void
    {
        $this->status = self::STATUS_PAUSED;
    }

    public function isPaused(): bool
    {
        return self::STATUS_PAUSED === $this->status;
    }

    /** A permanent redirect moved the feed; the caller has checked that the new address is free. */
    public function moveTo(string $url): void
    {
        $canonical = self::canonicalizeUrl($url);
        $this->canonicalUrl = $canonical;
        $this->canonicalUrlHash = hash('sha256', $canonical, true);
        $this->etag = null;
        $this->lastModified = null;
    }

    public function recordFailure(\Throwable $error, ?\DateTimeImmutable $now = null): void
    {
        ++$this->failureCount;
        $this->lastError = mb_substr($error->getMessage(), 0, 255);
        $delayHours = min(2 ** ($this->failureCount - 1), 24);
        $this->nextCollectionAt = ($now ?? new \DateTimeImmutable())->modify('+'.$delayHours.' hours');
    }

    public function isCollectionDue(\DateTimeImmutable $now): bool
    {
        return !$this->isPaused() && (null === $this->nextCollectionAt || $this->nextCollectionAt <= $now);
    }

    public function getFailureCount(): int
    {
        return $this->failureCount;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    private static function canonicalizeUrl(string $url): string
    {
        $parts = parse_url(trim($url));

        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('A feed URL must be an absolute HTTP(S) URL.');
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('A feed URL must use HTTP or HTTPS.');
        }

        if (isset($parts['user'], $parts['pass'])) {
            throw new \InvalidArgumentException('A feed URL must not contain credentials.');
        }

        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        $authority = str_contains($host, ':') ? '['.$host.']' : $host;
        if (null !== $port && !(('http' === $scheme && 80 === $port) || ('https' === $scheme && 443 === $port))) {
            $authority .= ':'.$port;
        }

        $path = $parts['path'] ?? '/';
        if ('' === $path) {
            $path = '/';
        }

        return $scheme.'://'.$authority.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
