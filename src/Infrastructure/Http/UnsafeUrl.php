<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

/** An address the application refuses to contact: malformed, carrying credentials, on a forbidden port or on a private network. */
final class UnsafeUrl extends \InvalidArgumentException
{
}
