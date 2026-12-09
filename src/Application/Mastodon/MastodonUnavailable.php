<?php

declare(strict_types=1);

namespace App\Application\Mastodon;

/** The Mastodon instance cannot be reached, answered something unusable, or the connection flow cannot complete. */
final class MastodonUnavailable extends \RuntimeException
{
}
