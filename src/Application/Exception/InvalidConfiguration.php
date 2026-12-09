<?php

declare(strict_types=1);

namespace App\Application\Exception;

/** A setting (environment variable) holds a value the application cannot use. */
final class InvalidConfiguration extends \InvalidArgumentException
{
}
