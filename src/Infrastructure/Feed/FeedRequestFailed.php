<?php

declare(strict_types=1);

namespace App\Infrastructure\Feed;

/** The site answered a feed request with an HTTP error status. */
final class FeedRequestFailed extends \RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('Feed request returned HTTP '.$status.'.');
    }
}
