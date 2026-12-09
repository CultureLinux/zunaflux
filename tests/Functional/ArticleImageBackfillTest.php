<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Maintenance\ArticleImageBackfill;
use App\Application\Reading\FeedHtmlSanitizer;
use App\Domain\Feed\ParsedFeedItem;
use App\Entity\Article;
use App\Tests\Support\RollbackKernelTestCase;

final class ArticleImageBackfillTest extends RollbackKernelTestCase
{
    public function testItFillsOnlyArticlesWithoutAFlagFollowingTheDisplayedBodyAndAcrossBatches(): void
    {
        $feed = $this->feed('backfill');
        $items = [
            'content-image' => new ParsedFeedItem('content-image', 'A', null, '<p>text</p>', '<img src="https://example.test/a.jpg">', null),
            'summary-image' => new ParsedFeedItem('summary-image', 'B', null, '<img src="https://example.test/b.jpg">', null, null),
            'content-wins' => new ParsedFeedItem('content-wins', 'C', null, '<img src="https://example.test/c.jpg">', '<p>no image in the content</p>', null),
            'plain' => new ParsedFeedItem('plain', 'D', null, 'text', null, null),
            'unsafe' => new ParsedFeedItem('unsafe', 'E', null, null, '<img src="javascript:alert(1)">', null),
        ];
        $articles = [];
        foreach ($items as $key => $item) {
            $articles[$key] = new Article($feed, $item);
            $this->em->persist($articles[$key]);
        }
        $computed = new Article($feed, new ParsedFeedItem('computed', 'F', null, null, null, null), false);
        $this->em->persist($computed);
        $this->em->flush();
        $this->db->executeStatement('UPDATE article SET has_image = 1 WHERE id = ?', [$computed->getId()->toBinary()]);

        $filled = (new ArticleImageBackfill($this->db, new FeedHtmlSanitizer()))->run(2, 30);

        self::assertGreaterThanOrEqual(5, $filled);
        $flag = fn (Article $article): mixed => $this->db->fetchOne('SELECT has_image FROM article WHERE id = ?', [$article->getId()->toBinary()]);
        self::assertSame(1, (int) $flag($articles['content-image']));
        self::assertSame(1, (int) $flag($articles['summary-image']));
        self::assertSame(0, (int) $flag($articles['content-wins']));
        self::assertSame(0, (int) $flag($articles['plain']));
        self::assertSame(0, (int) $flag($articles['unsafe']));
        self::assertSame(1, (int) $flag($computed), 'an already computed flag is never overwritten');
        self::assertSame(0, (new ArticleImageBackfill($this->db, new FeedHtmlSanitizer()))->run(2, 30), 'a second run has nothing left for these articles');
    }
}
