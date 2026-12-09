<?php

declare(strict_types=1);

namespace App\Application\Notification;

use Symfony\Component\Uid\Uuid;

/** Delivers the pending notification digest of one account. */
interface DigestSender
{
    /** @return int number of notifications accepted by the push services */
    public function send(Uuid $userId, \DateTimeImmutable $now): int;
}
