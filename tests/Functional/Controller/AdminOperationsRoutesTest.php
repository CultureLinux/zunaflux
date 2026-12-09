<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\Feed;
use App\Entity\FeedIncident;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\Support\CsrfTokens;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Administration routes beyond account management: registration quota, incidents and feed deletion. */
final class AdminOperationsRoutesTest extends WebTestCase
{
    use CsrfTokens;

    /** @var list<User> */
    private array $users = [];
    /** @var list<Feed> */
    private array $feeds = [];
    private ?int $storedLimit = null;
    private bool $limitRemembered = false;

    protected function tearDown(): void
    {
        $db = $this->connection();
        if ($this->limitRemembered) {
            $db->executeStatement('UPDATE registration_settings SET account_limit = ? WHERE id = 1', [$this->storedLimit]);
        }
        foreach ($this->feeds as $feed) {
            $db->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
        foreach ($this->users as $user) {
            $db->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
        parent::tearDown();
    }

    public function testTheRegistrationLimitIsAdministratorOnlyAndCsrfProtected(): void
    {
        $client = static::createClient();
        $client->loginUser($this->user());
        $client->request('POST', '/admin/registration-limit', ['_token' => 'x', 'account_limit' => '3']);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($this->user(admin: true));
        $client->request('POST', '/admin/registration-limit', ['_token' => 'invalid', 'account_limit' => '3']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($this->storedLimit, $this->limit());
    }

    public function testAnAdministratorSetsAndClearsTheRegistrationLimitAndInvalidValuesAreRefused(): void
    {
        $client = static::createClient();
        $client->loginUser($this->user(admin: true));

        $this->post($client, 'registration-limit', '/admin/registration-limit', ['account_limit' => '250']);
        self::assertResponseRedirects('/admin');
        self::assertSame(250, $this->limit());

        foreach (['-1', 'abc', '2.5', '007'] as $invalid) {
            $this->post($client, 'registration-limit', '/admin/registration-limit', ['account_limit' => $invalid]);
            self::assertResponseRedirects('/admin');
            self::assertSame(250, $this->limit(), 'the invalid value "'.$invalid.'" must not change the limit');
        }

        $this->post($client, 'registration-limit', '/admin/registration-limit', ['account_limit' => '']);
        self::assertNull($this->limit());
    }

    public function testAnIncidentIsAcknowledgedOnceByAnAdministratorWithAValidToken(): void
    {
        $client = static::createClient();
        $feed = $this->feed();
        $incident = new FeedIncident($feed, new \RuntimeException('Feed request returned HTTP 503.'));
        $this->entityManager()->persist($incident);
        $this->entityManager()->flush();
        $url = '/admin/incidents/'.$incident->getId().'/acknowledge';

        $client->loginUser($this->user());
        $client->request('POST', $url, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($this->user(admin: true));
        $client->request('POST', $url, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->acknowledgedAt($incident));

        $this->post($client, 'incident-'.$incident->getId(), $url);
        self::assertResponseRedirects('/admin');
        self::assertNotNull($this->acknowledgedAt($incident));

        $client->request('POST', '/admin/incidents/018f0000-0000-7000-8000-000000000000/acknowledge', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnUnusedFeedIsDeletedForEveryoneButNotOnceSomebodySubscribed(): void
    {
        $client = static::createClient();
        $client->loginUser($this->user(admin: true));
        $free = $this->feed();
        $followed = $this->feed();
        $follower = $this->user();
        $this->entityManager()->persist(new Subscription($follower, $followed));
        $this->entityManager()->flush();

        $this->post($client, 'delete-feed-'.$followed->getId(), '/admin/feeds/'.$followed->getId().'/delete', ['scope' => 'unused']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->rows('feed', $followed));

        $this->post($client, 'delete-feed-'.$free->getId(), '/admin/feeds/'.$free->getId().'/delete', ['scope' => 'unused']);
        self::assertResponseRedirects('/admin');
        self::assertSame(0, $this->rows('feed', $free));

        $this->post($client, 'delete-feed-'.$followed->getId(), '/admin/feeds/'.$followed->getId().'/delete', ['scope' => 'anything']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAFeedIsDeletedForAnOpenIncidentOnlyWhileTheIncidentIsOpen(): void
    {
        $client = static::createClient();
        $client->loginUser($this->user(admin: true));
        $feed = $this->feed();
        $incident = new FeedIncident($feed, new \RuntimeException('Feed request returned HTTP 404.'));
        $incident->acknowledge();
        $this->entityManager()->persist($incident);
        $this->entityManager()->flush();

        $this->post($client, 'delete-feed-'.$feed->getId(), '/admin/feeds/'.$feed->getId().'/delete', ['scope' => 'incident']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->rows('feed', $feed));
    }

    private function post(KernelBrowser $client, string $tokenId, string $url, array $fields = []): void
    {
        $client->request('POST', $url, ['_token' => $this->csrfToken($client, $tokenId)] + $fields);
    }

    private function user(bool $admin = false): User
    {
        $this->rememberLimit();
        $user = new User(($admin ? 'ops-admin' : 'ops-member').'-'.bin2hex(random_bytes(6)).'@example.test');
        if ($admin) {
            $user->addRole('ROLE_ADMIN');
        }
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $this->users[] = $user;
    }

    private function rememberLimit(): void
    {
        if (!$this->limitRemembered) {
            $this->storedLimit = $this->limit();
            $this->limitRemembered = true;
        }
    }

    private function feed(): Feed
    {
        $feed = new Feed('https://example.test/ops-'.bin2hex(random_bytes(6)));
        $this->entityManager()->persist($feed);
        $this->entityManager()->flush();

        return $this->feeds[] = $feed;
    }

    private function limit(): ?int
    {
        $value = $this->connection()->fetchOne('SELECT account_limit FROM registration_settings WHERE id = 1');

        return null === $value || false === $value ? null : (int) $value;
    }

    private function acknowledgedAt(FeedIncident $incident): mixed
    {
        return $this->connection()->fetchOne('SELECT acknowledged_at FROM feed_incident WHERE id = ?', [$incident->getId()->toBinary()]) ?: null;
    }

    private function rows(string $table, Feed $feed): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE id = ?', [$feed->getId()->toBinary()]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager()->getConnection();
    }
}
