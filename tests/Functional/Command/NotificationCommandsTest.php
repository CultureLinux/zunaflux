<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Application\Notification\DigestSender;
use App\Application\Notification\OutboxRelay;
use App\Command\RelayNotificationsCommand;
use App\Command\SendNotificationsCommand;
use App\Tests\Support\FrozenClock;
use App\Tests\Support\RollbackKernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/** Failure paths of the notification commands, through the narrow OutboxRelay and DigestSender interfaces. */
final class NotificationCommandsTest extends RollbackKernelTestCase
{
    public function testTheRelayCommandReportsFailureWithoutLeakingTheTransportError(): void
    {
        $relay = new class () implements OutboxRelay {
            public function dispatchPending(int $limit = 100, ?Uuid $feed = null): int
            {
                throw new \RuntimeException('amqp://user:secret-token@broker/queue refused the message');
            }
        };
        $tester = new CommandTester(new RelayNotificationsCommand($relay));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Notification relay failed; pending events are retained', $tester->getDisplay());
        self::assertStringNotContainsString('secret-token', $tester->getDisplay());
    }

    public function testTheRelayCommandReportsTheQueuedCount(): void
    {
        $relay = new class () implements OutboxRelay {
            public function dispatchPending(int $limit = 100, ?Uuid $feed = null): int
            {
                return 3;
            }
        };
        $tester = new CommandTester(new RelayNotificationsCommand($relay));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('3 notification event(s) queued.', $tester->getDisplay());
    }

    public function testAFailedRelayStillLetsPendingDigestsBeDeliveredButFailsTheCommand(): void
    {
        $user = $this->user('digest-after-relay');
        $subscription = $this->subscribe($user, $this->feed('digest-after-relay'));
        $this->em->flush();
        $this->db->insert('notification_pending', ['subscription_id' => $subscription->getId()->toBinary(), 'event_id' => Uuid::v7()->toBinary(), 'article_count' => 2, 'created_at' => '2026-12-09 08:00:00']);
        $relay = new class () implements OutboxRelay {
            public function dispatchPending(int $limit = 100, ?Uuid $feed = null): int
            {
                throw new \RuntimeException('transport down');
            }
        };
        $sender = new class () implements DigestSender {
            /** @var list<string> */
            public array $users = [];

            public function send(Uuid $userId, \DateTimeImmutable $now): int
            {
                $this->users[] = (string) $userId;

                return 1;
            }
        };
        $tester = new CommandTester(new SendNotificationsCommand($this->em, $sender, $relay, new FrozenClock(new \DateTimeImmutable('2026-12-09 12:00:00 UTC'))));

        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertContains((string) $user->getId(), $sender->users, 'the digest of the account is still sent');
        self::assertStringContainsString('Notification relay failed; pending events are retained.', $tester->getDisplay());
        self::assertStringContainsString('notification(s) accepted.', $tester->getDisplay());
    }

    public function testTheSendCommandSucceedsWhenTheRelayWorks(): void
    {
        $relay = new class () implements OutboxRelay {
            public int $calls = 0;

            public function dispatchPending(int $limit = 100, ?Uuid $feed = null): int
            {
                ++$this->calls;

                return 0;
            }
        };
        $sender = new class () implements DigestSender {
            public function send(Uuid $userId, \DateTimeImmutable $now): int
            {
                return 0;
            }
        };
        $tester = new CommandTester(new SendNotificationsCommand($this->em, $sender, $relay));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $relay->calls);
    }
}
