<?php

declare(strict_types=1);

namespace App\Infrastructure\Reading;

/** An article image cannot be relayed: unreachable, not an image, or an unsupported format. */
final class ImageUnavailable extends \RuntimeException
{
}
