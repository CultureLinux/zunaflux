<?php

declare(strict_types=1);

namespace App\Repository;

use App\Application\Reading\ArticleListFilter;
use App\Entity\Article;
use App\Entity\ArticleState;
use App\Entity\Subscription;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Article> */
class ArticleRepository extends ServiceEntityRepository
{
    /** innodb_ft_min_token_size default: shorter words are not indexed. */
    private const FULLTEXT_MIN_WORD = 3;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Article::class);
    }

    /**
     * One keyset page of an account's reading list, newest collected first.
     * Returns up to $limit rows; callers ask for one more than they display to know if a page follows.
     *
     * @return list<array<string, mixed>>
     */
    public function findPage(User $user, ArticleListFilter $filter, int $limit): array
    {
        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('a.id AS id, a.title AS title, a.url AS url, a.summary AS summary, a.hasImage AS hasImage, '
                .'CASE WHEN a.hasImage IS NULL THEN a.content ELSE \'\' END AS content, '
                .'a.publishedAt AS publishedAt, a.collectedAt AS collectedAt, f.title AS source, subscription.id AS '
                .'subscriptionId, subscription.customTitle AS subscriptionTitle, category.id AS categoryId, '
                .'category.name AS categoryName, s.isRead AS isRead, s.isFavorite AS isFavorite, s.isSaved AS isSaved')
            ->from(Article::class, 'a')
            ->innerJoin('a.feed', 'f')
            ->innerJoin(Subscription::class, 'subscription', 'WITH', 'subscription.feed = f AND subscription.user = :user AND subscription.enabled = true')
            ->leftJoin('subscription.category', 'category')
            ->leftJoin(ArticleState::class, 's', 'WITH', 's.article = a AND s.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('a.collectedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit);
        if (null !== $filter->cursor) {
            $query
                ->andWhere('a.collectedAt < :cursorDate OR (a.collectedAt = :cursorDate AND a.id < :cursorId)')
                ->setParameter('cursorDate', $filter->cursor['collectedAt'])
                ->setParameter('cursorId', $filter->cursor['id'], 'uuid');
        }
        if ('' !== $filter->search) {
            $this->applySearch($query, $filter->search);
        }
        if ($filter->zenOnly) {
            $query->andWhere('subscription.zenEnabled = true');
        }
        if (null !== $filter->subscription) {
            $query->andWhere('subscription.id = :subscription')->setParameter('subscription', $filter->subscription, 'uuid');
        }
        if (null !== $filter->category) {
            $query->andWhere('IDENTITY(subscription.category) = :category')->setParameter('category', $filter->category, 'uuid');
        }
        foreach (['isRead' => $filter->read, 'isFavorite' => $filter->favorite, 'isSaved' => $filter->saved] as $field => $value) {
            if (null !== $value) {
                $query->andWhere('COALESCE(s.'.$field.', false) = :'.$field)->setParameter($field, $value);
            }
        }
        if (null !== $filter->from) {
            $query->andWhere('COALESCE(a.publishedAt, a.collectedAt) >= :from')->setParameter('from', $filter->from);
        }
        if (null !== $filter->to) {
            $query->andWhere('COALESCE(a.publishedAt, a.collectedAt) <= :to')->setParameter('to', $filter->to);
        }

        return array_values($query->getQuery()->getArrayResult());
    }

    /**
     * Words of 3+ letters use the FULLTEXT index on title and summary (prefix match, all words required);
     * shorter words, which InnoDB does not index, keep a LIKE. The source's own and custom titles are
     * matched as a whole phrase.
     */
    private function applySearch(QueryBuilder $query, string $search): void
    {
        $search = mb_strtolower(trim($search));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $long = array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= self::FULLTEXT_MIN_WORD));
        $content = [];
        if ([] !== $long) {
            $content[] = 'MATCH_AGAINST(a.title, a.summary, :boolean) > 0';
            $query->setParameter('boolean', implode(' ', array_map(static fn (string $word): string => '+'.$word.'*', $long)));
        }
        foreach (array_values(array_diff($words, $long)) as $index => $word) {
            $content[] = sprintf("(LOWER(a.title) LIKE :short%1\$d ESCAPE '!' OR LOWER(a.summary) LIKE :short%1\$d ESCAPE '!')", $index);
            $query->setParameter('short'.$index, '%'.self::escapeLike($word).'%');
        }
        $alternatives = ["LOWER(f.title) LIKE :phrase ESCAPE '!'", "LOWER(subscription.customTitle) LIKE :phrase ESCAPE '!'"];
        if ([] !== $content) {
            array_unshift($alternatives, '('.implode(' AND ', $content).')');
        }
        $query->andWhere(implode(' OR ', $alternatives))->setParameter('phrase', '%'.self::escapeLike($search).'%');
    }

    private static function escapeLike(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
