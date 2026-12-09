<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\User;
use App\Entity\UserPreference;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class FeedExplorerControllerTest extends WebTestCase
{
    public function testExplorerShowsTranslatedCategoriesFlagsAndRightAlignedAddActions(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $admin = new User('feed-explorer-'.bin2hex(random_bytes(8)).'@example.test');
        $admin->addRole('ROLE_ADMIN');
        $preference = new UserPreference($admin);
        $preference->update(['locale' => 'en']);
        $entityManager->persist($admin);
        $entityManager->persist($preference);
        $entityManager->flush();

        try {
            $client->loginUser($admin);
            $client->request('GET', '/explorer');

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Explore sources');
            self::assertSelectorTextContains('[data-feed-category="actualites"]', 'News');
            self::assertSelectorTextContains('[data-feed-language="en"]', '🇬🇧');
            self::assertSelectorExists('article > .flex.items-center > [data-feed-add].ml-auto[aria-label] svg[aria-hidden="true"]');

            $client->request('GET', '/explorer?language=fr');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-feed-language="fr"]');
            self::assertSelectorNotExists('[data-feed-language="en"]');
            self::assertSelectorNotExists('[data-feed-category="sport"]');
            self::assertSelectorExists('[data-language-reset] svg[aria-hidden="true"]');
            self::assertSelectorCount(1, '[data-language-filter]');
            self::assertSelectorExists('[data-language-filter="fr"][aria-current="page"]');
            self::assertSelectorNotExists('[data-language-filter="en"], [data-language-filter="de"]');

            $client->request('GET', '/explorer?language=fr&category=cybersecurite');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-feed-category="cybersecurite"]');
            self::assertSelectorNotExists('[data-feed-category="actualites"]');
            self::assertSelectorExists('[data-category-filter-reset][href="/explorer?language=fr"] svg[aria-hidden="true"]');
        } finally {
            $entityManager->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$admin->getId()->toBinary()]);
        }
    }

    public function testExplorerLinksToCommunityAtlasesThroughModals(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User('feed-explorer-atlas-'.bin2hex(random_bytes(8)).'@example.test');
        $entityManager->persist($user);
        $entityManager->persist(new UserPreference($user));
        $entityManager->flush();

        try {
            $client->loginUser($user);
            $client->request('GET', '/explorer');

            self::assertResponseIsSuccessful();
            self::assertSelectorCount(2, '[data-atlas-open]');
            self::assertSelectorExists('[data-atlas-open="fr"][data-open-delete="atlas-fr"] svg[aria-hidden="true"]');
            self::assertSelectorExists('[data-atlas-open="en"][data-open-delete="atlas-en"]');
            self::assertSelectorExists('dialog#atlas-fr [data-atlas-link][href="https://atlasflux.saynete.com/"][rel="noopener noreferrer"][target="_blank"]');
            self::assertSelectorExists('dialog#atlas-en [data-atlas-link][href="https://atlasfeed.saynete.com/"][rel="noopener noreferrer"]');
            self::assertSelectorCount(2, 'dialog[data-atlas-dialog] [data-atlas-mastodon][href="https://piaille.fr/@atlas_des_flux@pouet.chapril.org"][rel="noopener noreferrer"]');
            self::assertSelectorTextContains('dialog#atlas-fr', '@atlas_des_flux@pouet.chapril.org');
        } finally {
            $entityManager->getConnection()->executeStatement('DELETE FROM app_user WHERE id = ?', [$user->getId()->toBinary()]);
        }
    }
}
