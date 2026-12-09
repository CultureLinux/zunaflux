<?php

declare(strict_types=1);

namespace App\Application\Notification;

use Symfony\Component\Uid\Uuid;

/** Hands the durable collection events of the outbox over to the message bus. */
interface OutboxRelay
{
    /**
     * @param Uuid|null $feed only the events of this feed
     *
     * @return int number of events dispatched
     */
    public function dispatchPending(int $limit = 100, ?Uuid $feed = null): int;
}
