<?php

declare(strict_types=1);

namespace App\Application\Mastodon;

/** A stored Mastodon access token is malformed or cannot be decrypted with the current key. */
final class InvalidStoredToken extends \RuntimeException
{
}
