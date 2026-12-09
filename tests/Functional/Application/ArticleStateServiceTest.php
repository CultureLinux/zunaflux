<?php

declare(strict_types=1);

namespace App\Tests\Functional\Application;

use App\Repository\SubscriptionRepository;
use App\Repository\ArticleStateRepository;
use App\Application\Reading\ArticleStateService;
use App\Entity\ArticleState;
use App\Tests\Support\FrozenClock;
use App\Tests\Support\RollbackKernelTestCase;

final class ArticleStateServiceTest extends RollbackKernelTestCase
{
    public function testReadingAnArticleCreatesItsStateAndRecordsTheFirstReadOnce(): void
    {
        $user = $this->user();
        $feed = $this->feed();
        $article = $this->article($feed);
        $this->subscribe($user, $feed);
        $this->em->flush();
        $service = self::getContainer()->get(ArticleStateService::class);

        $state = $service->update($user, $article, ['isRead' => true]);
        self::assertTrue($state->isRead());
        $service->update($user, $article, ['isRead' => false]);
        $service->update($user, $article, ['isRead' => true]);

        $userId = $user->getId()->toBinary();
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM article_state WHERE user_id = ?', [$userId]));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM first_read_event WHERE user_id = ?', [$userId]));
        self::assertSame(1, $this->scalar('SELECT COALESCE(SUM(first_reads), 0) FROM reading_daily_stat WHERE user_id = ?', [$userId]));
    }

    public function testFavoriteAndSavedAreIndependentFromTheReadFlag(): void
    {
        $user = $this->user();
        $feed = $this->feed();
        $article = $this->article($feed);
        $this->subscribe($user, $feed);
        $this->em->flush();
        $service = self::getContainer()->get(ArticleStateService::class);

        $state = $service->update($user, $article, ['isFavorite' => true, 'isSaved' => true]);

        self::assertTrue($state->isFavorite());
        self::assertTrue($state->isSaved());
        self::assertFalse($state->isRead());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM first_read_event WHERE user_id = ?', [$user->getId()->toBinary()]));
    }

    public function testUpdateManyAppliesChangesInBulkAndIgnoresInaccessibleArticles(): void
    {
        $user = $this->user();
        $stranger = $this->user();
        $feed = $this->feed();
        $foreignFeed = $this->feed('foreign');
        $first = $this->article($feed, 'one');
        $second = $this->article($feed, 'two');
        $foreign = $this->article($foreignFeed, 'foreign');
        $this->subscribe($user, $feed);
        $this->subscribe($stranger, $foreignFeed);
        $this->em->flush();
        $service = self::getContainer()->get(ArticleStateService::class);
        $service->update($user, $first, ['isRead' => true]);
        $userId = $user->getId()->toBinary();
        $ids = [(string) $first->getId(), (string) $second->getId(), (string) $foreign->getId(), 'not-a-uuid'];

        self::assertSame(2, $service->updateMany($user, $ids, ['isFavorite' => true, 'isRead' => false]));

        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM article_state WHERE user_id = ? AND is_favorite = 1 AND is_read = 0 AND read_at IS NULL', [$userId]));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM article_state WHERE article_id = ?', [$foreign->getId()->toBinary()]));

        self::assertSame(2, $service->updateMany($user, $ids, ['isFavorite' => false, 'isSaved' => true]));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM article_state WHERE user_id = ? AND is_favorite = 0 AND is_saved = 1', [$userId]));
        self::assertSame(0, $service->updateMany($user, [], ['isSaved' => true]));
    }

    public function testUpdateManyRefusesToMarkAsRead(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::getContainer()->get(ArticleStateService::class)->updateMany($this->user(), [], ['isRead' => true]);
    }

    public function testAnArticleOfAnUnfollowedOrDisabledSourceIsInaccessible(): void
    {
        $user = $this->user();
        $stranger = $this->user();
        $feed = $this->feed();
        $article = $this->article($feed);
        $disabledFeed = $this->feed('disabled');
        $disabledArticle = $this->article($disabledFeed);
        $this->subscribe($stranger, $feed);
        $this->subscribe($user, $disabledFeed)->disable();
        $this->em->flush();
        $service = self::getContainer()->get(ArticleStateService::class);

        foreach ([$article, $disabledArticle] as $inaccessible) {
            try {
                $service->update($user, $inaccessible, ['isRead' => true]);
                self::fail('The article must be inaccessible.');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM article_state WHERE user_id = ?', [$user->getId()->toBinary()]));
    }

    public function testStatesAreScopedPerUser(): void
    {
        $first = $this->user();
        $second = $this->user();
        $feed = $this->feed();
        $article = $this->article($feed);
        $this->subscribe($first, $feed);
        $this->subscribe($second, $feed);
        $this->em->flush();
        $service = self::getContainer()->get(ArticleStateService::class);

        $service->update($first, $article, ['isRead' => true]);

        self::assertNull($this->em->getRepository(ArticleState::class)->findOneBy(['user' => $second, 'article' => $article]));
    }

    public function testTimestampsComeFromTheInjectedClock(): void
    {
        $user = $this->user();
        $feed = $this->feed();
        $article = $this->article($feed);
        $this->subscribe($user, $feed);
        $this->em->flush();
        $service = new ArticleStateService($this->em, self::getContainer()->get(ArticleStateRepository::class), self::getContainer()->get(SubscriptionRepository::class), new FrozenClock(new \DateTimeImmutable('2030-05-05 10:00:00')));

        $state = $service->update($user, $article, ['isRead' => true]);

        self::assertSame('2030-05-05 10:00:00', $state->getReadAt()?->format('Y-m-d H:i:s'));
        $userId = $user->getId()->toBinary();
        self::assertSame('2030-05-05 10:00:00', $this->db->fetchOne('SELECT first_read_at FROM first_read_event WHERE user_id = ?', [$userId]));
        self::assertSame('2030-05-05', $this->db->fetchOne('SELECT stat_date FROM reading_daily_stat WHERE user_id = ?', [$userId]));
    }
}
