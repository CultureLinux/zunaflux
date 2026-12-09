<?php

declare(strict_types=1);

namespace App\Domain\Feed;

/** The site answered "410 Gone": the feed was removed on purpose. */
final class FeedGone extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Feed request returned HTTP 410.');
    }
}
