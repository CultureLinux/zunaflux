<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Domain\Feed\ParsedFeedItem;
use App\Entity\Article;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\UserPreference;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ArticleControllerTest extends WebTestCase
{
    public function testCategoryMarkReadIsScopedToTheOwnerAndRequiresCsrf(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new User('category-owner-'.bin2hex(random_bytes(8)).'@example.test');
        $other = new User('category-other-'.bin2hex(random_bytes(8)).'@example.test');
        $category = new \App\Entity\Category($owner, 'Test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $article = new Article($feed, new ParsedFeedItem('one', 'Article', null, null, null, null));
        $subscription = new Subscription($owner, $feed);
        $subscription->assignCategory($category);
        foreach ([$owner, $other, $category, $feed, $article, $subscription, new Subscription($other, $feed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $path = '/categories/'.$category->getId().'/mark-read';

        try {
            $client->loginUser($owner);
            $crawler = $client->request('GET', '/articles');
            self::assertSelectorCount(1, 'form[data-category-id="'.$category->getId().'"]');
            $token = $crawler->filter('form[data-category-id="'.$category->getId().'"] input[name="_token"]')->first()->attr('value');
            $client->request('POST', $path, ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($other);
            $client->request('POST', $path, ['_token' => $token]);
            self::assertResponseStatusCodeSame(404);
            $client->loginUser($owner);
            $crawler = $client->request('GET', '/articles');
            $token = $crawler->filter('form[data-category-id="'.$category->getId().'"] input[name="_token"]')->first()->attr('value');
            $client->request('POST', $path, ['_token' => $token]);
            self::assertResponseRedirects();
            $em->clear();
            $states = $em->getRepository(\App\Entity\ArticleState::class)->findAll();
            $ownStates = array_filter($states, static fn ($state) => $state->getUser()->getId()->equals($owner->getId()) && $state->getArticle()->getId()->equals($article->getId()) && $state->isRead());
            $otherStates = array_filter($states, static fn ($state) => $state->getUser()->getId()->equals($other->getId()) && $state->getArticle()->getId()->equals($article->getId()));
            self::assertCount(1, $ownStates);
            self::assertCount(0, $otherStates);
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$owner->getId()->toBinary(), $other->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testSourceMarkReadControlsAreAvailableWithoutTheReadingSidebar(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('source-controls-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $subscription = new Subscription($user, $feed);
        foreach ([$user, $feed, $subscription] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        try {
            $client->loginUser($user);
            $client->request('GET', '/articles');
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(1, 'form[data-source-mark-read][action="/subscriptions/'.$subscription->getId().'/mark-read"] input[name="_token"]');
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testUnreadCounterWorksWithSubscribedFeeds(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('zen-count-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $article = new Article($feed, new ParsedFeedItem('one', 'Article', null, null, null, null));
        foreach ([$user, $feed, $article, new Subscription($user, $feed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/statistics/counters');
            self::assertResponseIsSuccessful();
            $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, (int) $result['all']['unread_count']);
            self::assertSame((string) $feed->getId(), $result['feeds'][0]['id']);
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testGlobalZenSkipsOptedOutSourcesWhileTargetedZenKeepsThem(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('zen-scope-'.bin2hex(random_bytes(8)).'@example.test');
        $stranger = new User('zen-stranger-'.bin2hex(random_bytes(8)).'@example.test');
        $category = new \App\Entity\Category($user, 'Zen');
        $included = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $excluded = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $includedSubscription = new Subscription($user, $included);
        $excludedSubscription = new Subscription($user, $excluded);
        $excludedSubscription->includeInZen(false);
        $includedSubscription->assignCategory($category);
        $excludedSubscription->assignCategory($category);
        $strangerSubscription = new Subscription($stranger, $included);
        foreach ([$user, $stranger, $category, $included, $excluded, new Article($included, new ParsedFeedItem('in', 'Inclus', null, null, null, null)), new Article($excluded, new ParsedFeedItem('out', 'Exclu', null, null, null, null)), $includedSubscription, $excludedSubscription, $strangerSubscription] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $titles = fn (): array => array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], 'title');
        try {
            $client->loginUser($user);

            $client->request('GET', '/api/articles?read=0&zen=1');
            self::assertSame(['Inclus'], $titles(), 'The global zen leaves out the opted-out source.');

            $client->request('GET', '/api/articles?read=0');
            self::assertEqualsCanonicalizing(['Inclus', 'Exclu'], $titles(), 'The regular list is not affected by the zen setting.');

            $client->request('GET', '/api/articles?read=0&subscription='.$excludedSubscription->getId());
            self::assertSame(['Exclu'], $titles(), 'A targeted zen of an opted-out source still works.');

            $client->request('GET', '/api/articles?read=0&category='.$category->getId());
            self::assertEqualsCanonicalizing(['Inclus', 'Exclu'], $titles(), 'A targeted zen of a category keeps all its active sources.');

            $client->request('GET', '/api/articles?read=0&subscription='.$strangerSubscription->getId());
            self::assertSame([], $titles(), 'Another account’s subscription yields nothing.');

            $client->request('GET', '/api/statistics/counters');
            $counters = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['all'];
            self::assertSame(2, (int) $counters['unread_count']);
            self::assertSame(1, (int) $counters['zen_unread_count']);
        } finally {
            foreach ([$user, $stranger] as $account) {
                $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$account->getId()->toBinary()]);
            }
            foreach ([$included, $excluded] as $feed) {
                $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
            }
        }
    }

    public function testReadingSourcesListsOwnActiveSourcesWithCounters(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('sources-api-'.bin2hex(random_bytes(8)).'@example.test');
        $stranger = new User('sources-stranger-'.bin2hex(random_bytes(8)).'@example.test');
        $category = new \App\Entity\Category($user, 'Veille');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $inactiveFeed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $subscription = new Subscription($user, $feed);
        $subscription->assignCategory($category);
        $subscription->includeInZen(false);
        $inactive = new Subscription($user, $inactiveFeed);
        $inactive->disable();
        $strangerFeed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        foreach ([$user, $stranger, $category, $feed, $inactiveFeed, $strangerFeed, $subscription, $inactive, new Subscription($stranger, $strangerFeed), new Article($feed, new ParsedFeedItem('a', 'A', null, null, null, null)), new Article($feed, new ParsedFeedItem('b', 'B', null, null, null, null))] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/reading/sources');
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([['id' => (string) $category->getId(), 'name' => 'Veille']], $data['categories']);
            self::assertCount(1, $data['sources'], 'Inactive sources and other accounts’ sources are not listed.');
            self::assertSame((string) $subscription->getId(), $data['sources'][0]['id']);
            self::assertSame((string) $category->getId(), $data['sources'][0]['categoryId']);
            self::assertSame([2, 0, false], [$data['sources'][0]['unread'], $data['sources'][0]['read'], $data['sources'][0]['zen']]);
        } finally {
            foreach ([$user, $stranger] as $account) {
                $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$account->getId()->toBinary()]);
            }
            foreach ([$feed, $inactiveFeed, $strangerFeed] as $item) {
                $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$item->getId()->toBinary()]);
            }
        }

        $client->request('GET', '/api/reading/sources');
        self::assertResponseStatusCodeSame(302);
    }

    public function testListExposesOnlyLocalImagePathsForArticlesWithImages(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('list-image-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $withImage = new Article($feed, new ParsedFeedItem('image', 'Avec image', null, null, '<img src="https://example.test/image.jpg">', null));
        $withoutImage = new Article($feed, new ParsedFeedItem('plain', 'Sans image', null, null, '<p>Texte</p>', null));
        foreach ([$user, $feed, $withImage, $withoutImage, new Subscription($user, $feed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/articles');
            self::assertResponseIsSuccessful();
            $items = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], null, 'id');
            self::assertSame('/api/articles/'.$withImage->getId().'/images/0', $items[(string) $withImage->getId()]['imageUrl']);
            self::assertNull($items[(string) $withoutImage->getId()]['imageUrl']);
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testImageRelayIsCachedPrivatelyAndRevalidatesWithoutFetchingTheSource(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('image-cache-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $article = new Article($feed, new ParsedFeedItem('cache', 'Cache', null, null, '<img src="https://example.test/image.jpg">', null));
        foreach ([$user, $feed, $article, new Subscription($user, $feed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($user);
            // The ETag is derived from the source URL, so a matching validator is answered before any remote fetch.
            $client->request('GET', '/api/articles/'.$article->getId().'/images/0', server: ['HTTP_IF_NONE_MATCH' => '"'.hash('sha256', 'https://example.test/image.jpg').'"']);
            self::assertResponseStatusCodeSame(304);
            $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
            self::assertStringContainsString('private', $cacheControl);
            self::assertStringContainsString('max-age=86400', $cacheControl);
            self::assertStringNotContainsString('no-store', $cacheControl);
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testZenIncludesImagesFromTheSummaryAlongsideTheFullContent(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('zen-image-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)));
        $summary = '<p>Texte du résumé <img src="https://example.test/shared.jpg"><img src="https://example.test/summary.jpg" alt="Photo du résumé"></p>';
        $article = new Article($feed, new ParsedFeedItem('zen-image', 'Avec résumé', null, $summary, '<p>Texte intégral <img src="https://example.test/shared.jpg"></p>', null));
        $summaryOnly = new Article($feed, new ParsedFeedItem('summary-only', 'Résumé seul', null, $summary, null, null));
        foreach ([$user, $feed, $article, $summaryOnly, new Subscription($user, $feed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        try {
            $client->loginUser($user);
            $path = '/api/articles/'.$article->getId();
            $client->request('GET', $path.'?zen=1');
            self::assertResponseIsSuccessful();
            $html = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['safeHtml'];
            self::assertStringContainsString('Texte intégral', $html);
            self::assertStringNotContainsString('Texte du résumé', $html);
            self::assertStringContainsString('src="'.$path.'/images/0"', $html);
            self::assertStringContainsString('src="'.$path.'/images/1?summary=1" alt="Photo du résumé"', $html);
            self::assertSame(2, substr_count($html, '<img '));

            $client->request('GET', '/api/articles/'.$summaryOnly->getId().'?zen=1');
            self::assertResponseIsSuccessful();
            $html = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['safeHtml'];
            self::assertStringContainsString('Texte du résumé', $html);
            self::assertStringContainsString('src="/api/articles/'.$summaryOnly->getId().'/images/1"', $html);
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
            $em->getConnection()->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testHomeRedirectsAuthenticatedUsersToReading(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('home-'.bin2hex(random_bytes(8)).'@example.test');
        $em->persist($user);
        $em->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/');
            self::assertResponseRedirects('/articles');
            $crawler = $client->request('GET', '/articles');
            self::assertSame('/articles', $crawler->filter('nav[aria-label="Navigation principale"] a')->first()->attr('href'));
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }

    public function testSavedThemeIsAppliedAcrossAuthenticatedPages(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('theme-'.bin2hex(random_bytes(8)).'@example.test');
        $preference = new UserPreference($user);
        $em->persist($user);
        $em->persist($preference);
        $em->flush();
        try {
            $client->loginUser($user);
            $crawler = $client->request('GET', '/preferences');
            self::assertSelectorExists('html[data-theme="system"]');
            $form = $crawler->filter('main form')->first()->form();
            $form['theme'] = 'light';
            $client->submit($form);
            $client->followRedirect();
            self::assertSelectorExists('html[data-theme="light"]');
            $client->request('GET', '/subscriptions');
            self::assertSelectorExists('html[data-theme="light"]');
            $crawler = $client->request('GET', '/preferences');
            $form = $crawler->filter('main form')->first()->form();
            $form['theme'] = 'dark';
            $client->submit($form);
            $client->followRedirect();
            self::assertSelectorExists('html[data-theme="dark"]');
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }

    public function testMarkFeedReadOnlyChangesTheOwnersArticlesAndRequiresCsrf(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $owner = new User('mark-feed-'.bin2hex(random_bytes(8)).'@example.test');
        $other = new User('mark-other-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)).'/mark-feed');
        $feed->recordFailure(new \RuntimeException('Collecte indisponible'));
        $article = new Article($feed, new ParsedFeedItem('one', 'Article', null, null, null, null));
        $subscription = new Subscription($owner, $feed);
        $otherSubscription = new Subscription($other, $feed);
        $preference = new UserPreference($owner);
        $preference->update(['sidebarCollapsed' => true]);
        foreach ([$owner, $other, $feed, $article, $subscription, $otherSubscription, $preference] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($owner);
            $client->request('POST', '/subscriptions/'.$subscription->getId().'/mark-read', ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(403);
            $crawler = $client->request('GET', '/articles');
            self::assertSelectorExists('[data-reading-source][data-unread="1"][data-read="0"]');
            self::assertSelectorExists('[data-reading-source] [data-feed-warning]');
            self::assertSame('1', trim($crawler->filter('[data-unread-subscription="'.$subscription->getId().'"]')->text()));
            $form = $crawler->filter('form[action="/subscriptions/'.$subscription->getId().'/mark-read"]')->form();
            $client->submit($form);
            self::assertResponseRedirects();
            self::assertStringContainsString('/articles?', (string) $client->getResponse()->headers->get('Location'));
            $connection = $em->getConnection();
            self::assertSame(1, (int) $connection->fetchOne('SELECT is_read FROM article_state WHERE user_id = ? AND article_id = ?', [$owner->getId()->toBinary(), $article->getId()->toBinary()], [\Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::BINARY]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM article_state WHERE user_id = ? AND article_id = ?', [$other->getId()->toBinary(), $article->getId()->toBinary()]));
            $crawler = $client->followRedirect();
            self::assertSame('0', trim($crawler->filter('[data-unread-subscription="'.$subscription->getId().'"]')->text()));
            self::assertSelectorExists('[data-reading-source][data-unread="0"][data-read="1"]');
            $client->request('POST', '/subscriptions/'.$otherSubscription->getId().'/mark-read', ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $connection = $em->getConnection();
            $connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$owner->getId()->toBinary(), $other->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
        }
    }

    public function testDesktopLayoutUsesPreferenceAndShowsOnlyOwnActiveSources(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('layout-'.bin2hex(random_bytes(8)).'@example.test');
        $other = new User('layout-other-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)).'/layout');
        $otherFeed = new Feed('https://example.test/'.bin2hex(random_bytes(8)).'/private');
        $feed->refreshMetadata('Ma source de lecture', null);
        $otherFeed->refreshMetadata('Source privée extérieure', null);
        $preference = new UserPreference($user);
        $category = new \App\Entity\Category($user, 'Actualités');
        $privateCategory = new \App\Entity\Category($other, 'Catégorie privée');
        $subscription = new Subscription($user, $feed);
        $subscription->assignCategory($category);
        foreach ([$user, $other, $feed, $otherFeed, $preference, $category, $privateCategory, $subscription, new Subscription($other, $otherFeed)] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/articles');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('.reading-workspace');
            $preference->update(['sidebarCollapsed' => true]);
            $em->flush();
            $client->request('GET', '/articles');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.reading-workspace .reading-sidebar');
            self::assertSelectorExists('.reading-sidebar [data-reading-category="'.$category->getId().'"]');
            self::assertSelectorExists('.reading-sidebar [data-reading-category-group="'.$category->getId().'"] [data-reading-source]');
            self::assertSelectorNotExists('.reading-sidebar [data-reading-category="'.$privateCategory->getId().'"]');
            self::assertStringContainsString('Ma source de lecture', $client->getResponse()->getContent());
            self::assertStringNotContainsString('Source privée extérieure', $client->getResponse()->getContent());
        } finally {
            $connection = $em->getConnection();
            $connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$user->getId()->toBinary(), $other->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id IN (?, ?)', [$feed->getId()->toBinary(), $otherFeed->getId()->toBinary()]);
        }
    }

    /** Removing the reading access control must make this contract fail. */
    public function testTheReadingPageRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/articles');

        self::assertResponseRedirects('/login');
    }

    public function testArticleImagesRequireAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/articles/018f0000-0000-7000-8000-000000000000/images/0');

        self::assertResponseRedirects('/login');
    }

    /** Removing JSON endpoint protection must make this contract fail. */
    public function testTheReadingJsonEndpointRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/articles');

        self::assertResponseRedirects('/login');
    }

    /** Removing the subscription join from the query must make this contract fail. */
    public function testTheReadingJsonEndpointListsOnlyTheAuthenticatedUsersSubscribedArticles(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('reader-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://example.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $article = new Article($feed, new ParsedFeedItem('article-1', 'Article privé&#58; veille', null, '<p>J&#8217;ai découvert &amp; testé [&#8230;]</p>', null, null));
        $subscription = new Subscription($user, $feed);
        $category = new \App\Entity\Category($user, 'Actualités');
        $subscription->assignCategory($category);
        $entityManager->persist($user);
        $entityManager->persist($category);
        $entityManager->persist($feed);
        $entityManager->persist($article);
        $entityManager->persist($subscription);
        $entityManager->flush();

        try {
            $client->loginUser($user);
            $client->request('GET', '/api/articles');

            self::assertResponseIsSuccessful();
            self::assertJson($client->getResponse()->getContent());
            $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertContains('Article privé: veille', array_column($payload['items'], 'title'));
            self::assertSame((string) $subscription->getId(), $payload['items'][0]['subscriptionId']);
            self::assertSame((string) $category->getId(), $payload['items'][0]['categoryId']);
            self::assertSame('Actualités', $payload['items'][0]['categoryName']);
            self::assertSame('J’ai découvert & testé […]', $payload['items'][0]['summary']);
            $client->request('GET', '/api/articles?subscription='.$subscription->getId());
            self::assertResponseIsSuccessful();
            $filtered = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['Article privé: veille'], array_column($filtered['items'], 'title'));
            $client->request('GET', '/api/articles?category='.$category->getId());
            self::assertResponseIsSuccessful();
            $filtered = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['Article privé: veille'], array_column($filtered['items'], 'title'));
            $client->request('GET', '/api/articles/'.$article->getId());
            self::assertResponseIsSuccessful();
            $detail = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('Article privé: veille', $detail['title']);
        } finally {
            $connection = $entityManager->getConnection();
            $connection->executeStatement('DELETE FROM article WHERE id = ?', [$article->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM subscription WHERE id = ?', [$subscription->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }

    /** Removing either the FULLTEXT condition or the subscription join must make this contract fail. */
    public function testSearchReturnsOnlyMatchingArticlesVisibleToTheAuthenticatedUser(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('search-reader-'.bin2hex(random_bytes(8)).'@example.test');
        $otherUser = new User('search-other-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://search.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $hiddenFeed = new Feed('https://search-hidden.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $feed->refreshMetadata('Journal Veille Technique', null);
        $hiddenFeed->refreshMetadata('Journal Veille Technique', null);
        $visibleArticle = new Article($feed, new ParsedFeedItem('visible', 'Observabilité Kubernetes', null, 'Métriques et traces.', null, null));
        $hiddenArticle = new Article($hiddenFeed, new ParsedFeedItem('hidden', 'Observabilité confidentielle', null, 'Ne doit pas être exposé.', null, null));
        $subscription = new Subscription($user, $feed);
        $subscription->rename('Ma source personnelle');
        $entityManager->persist($user);
        $entityManager->persist($otherUser);
        $entityManager->persist($feed);
        $entityManager->persist($hiddenFeed);
        $entityManager->persist($visibleArticle);
        $entityManager->persist($hiddenArticle);
        $entityManager->persist($subscription);
        $entityManager->flush();

        try {
            $client->loginUser($user);
            $client->request('GET', '/api/articles?q=observabilite');

            self::assertResponseIsSuccessful();
            $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['Observabilité Kubernetes'], array_column($payload['items'], 'title'));
            foreach (['veille technique', 'source personnelle'] as $term) {
                $client->request('GET', '/api/articles?q='.urlencode($term));
                self::assertResponseIsSuccessful();
                $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(['Observabilité Kubernetes'], array_column($payload['items'], 'title'));
            }
        } finally {
            $connection = $entityManager->getConnection();
            $connection->executeStatement('DELETE FROM article WHERE id IN (?, ?)', [$visibleArticle->getId()->toBinary(), $hiddenArticle->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM subscription WHERE id = ?', [$subscription->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id = ?', [$hiddenFeed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$user->getId()->toBinary(), $otherUser->getId()->toBinary()]);
        }
    }

    /** Removing the authenticated navigation must make this contract fail. */
    public function testTheReadingPageProvidesTheAuthenticatedNavigation(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('navigation-'.bin2hex(random_bytes(8)).'@example.test');
        $entityManager->persist($user);
        $entityManager->flush();

        try {
            $client->loginUser($user);
            $client->request('GET', '/articles');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('nav[aria-label="Navigation principale"] a[href="/articles"]');
            self::assertSelectorExists('form[action="/logout"][method="post"] input[name="_csrf_token"]');
            self::assertSelectorCount(2, '[data-article-dialog] [data-article-read]');
            self::assertSelectorCount(2, '[data-article-dialog] [data-article-favorite]');
            self::assertSelectorCount(2, '[data-article-dialog] [data-article-saved]');
            self::assertSelectorCount(2, '[data-article-dialog] [data-article-link]');
            self::assertSelectorNotExists('[data-mark-before]');
            self::assertSelectorExists('[data-read-filter] option[value="0"]');
            self::assertSelectorExists('[data-select-all]');
            self::assertSelectorExists('[data-clear-source]');
            self::assertSelectorExists('[data-bulk-read][aria-label]');
            self::assertSelectorExists('[data-bulk-unsave][aria-label]');
        } finally {
            $entityManager->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }

    /** Words of 3+ letters go through the FULLTEXT index as prefixes; shorter ones and wildcards are handled in SQL LIKE. */
    public function testSearchMatchesWordPrefixesShortWordsAndTreatsWildcardsAsPlainText(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('search-words-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://search-words.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $feed->refreshMetadata('Fil neutre', null);
        $articles = [
            'kube' => new Article($feed, new ParsedFeedItem('kube', 'Observabilité Kubernetes', null, 'Métriques et traces.', null, null)),
            'short' => new Article($feed, new ParsedFeedItem('short', 'Cap sur xq9', null, 'Un résumé sans rapport.', null, null)),
            'rate' => new Article($feed, new ParsedFeedItem('rate', 'Réduction de 100% garantie', null, 'Offre limitée.', null, null)),
        ];
        $subscription = new Subscription($user, $feed);
        foreach ([$user, $feed, $subscription, ...array_values($articles)] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $titles = static function (string $query) use ($client): array {
            $client->request('GET', '/api/articles?q='.urlencode($query));
            self::assertResponseIsSuccessful();

            return array_column(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], 'title');
        };
        try {
            $client->loginUser($user);
            self::assertSame(['Observabilité Kubernetes'], $titles('kube'), 'a prefix of a word matches');
            self::assertSame(['Observabilité Kubernetes'], $titles('metriques kubernetes'), 'words need not be adjacent, nor in the same column');
            self::assertSame([], $titles('kubernetes inexistant'), 'every word is required');
            self::assertSame(['Cap sur xq9'], $titles('xq'), 'a word shorter than 3 letters falls back to LIKE');
            self::assertSame(['Réduction de 100% garantie'], $titles('100%'));
            self::assertSame([], $titles('%'), 'a wildcard is plain text, not "match everything"');
            self::assertSame([], $titles('_'), 'an underscore is plain text too');
        } finally {
            $connection = $entityManager->getConnection();
            $connection->executeStatement('DELETE FROM article WHERE feed_id = ?', [$feed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM subscription WHERE id = ?', [$subscription->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id = ?', [$feed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }

    public function testBulkMarkAsReadIsSetBasedAndKeepsTheSkippedContract(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('bulk-read-'.bin2hex(random_bytes(8)).'@example.test');
        $feed = new Feed('https://bulk-read.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $foreignFeed = new Feed('https://bulk-read-foreign.test/'.bin2hex(random_bytes(8)).'/feed.xml');
        $mine = new Article($feed, new ParsedFeedItem('mine', 'Mine', null, null, null, null));
        $foreign = new Article($foreignFeed, new ParsedFeedItem('foreign', 'Foreign', null, null, null, null));
        $subscription = new Subscription($user, $feed);
        foreach ([$user, $feed, $foreignFeed, $subscription, $mine, $foreign] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        try {
            $client->loginUser($user);
            $token = (string) $client->request('GET', '/articles')->filter('[data-article-actions]')->attr('data-csrf-token');
            $post = static function (array $ids) use ($client, $token): array {
                $client->request('POST', '/api/articles/bulk', server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['ids' => $ids, 'isRead' => true], JSON_THROW_ON_ERROR));
                self::assertResponseIsSuccessful();

                return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            };

            self::assertSame(['matched' => 1, 'changed' => 1, 'skipped' => 0], $post([(string) $mine->getId()]));
            self::assertSame(['matched' => 1, 'changed' => 1, 'skipped' => 0], $post([(string) $mine->getId()]), 'an already read article is not an error');
            self::assertSame(['matched' => 2, 'changed' => 1, 'skipped' => 1], $post([(string) $mine->getId(), (string) $foreign->getId()]), 'another account\'s article is skipped');
            self::assertSame(1, (int) $entityManager->getConnection()->fetchOne('SELECT is_read FROM article_state WHERE user_id = ? AND article_id = ?', [$user->getId()->toBinary(), $mine->getId()->toBinary()]));
        } finally {
            $connection = $entityManager->getConnection();
            $connection->executeStatement('DELETE FROM article WHERE feed_id IN (?, ?)', [$feed->getId()->toBinary(), $foreignFeed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM subscription WHERE id = ?', [$subscription->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM feed WHERE id IN (?, ?)', [$feed->getId()->toBinary(), $foreignFeed->getId()->toBinary()]);
            $connection->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }
}
