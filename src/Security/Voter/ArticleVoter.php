<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Article;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * An article is readable by the accounts that follow its source with an enabled subscription.
 *
 * @extends Voter<string, Article>
 */
final class ArticleVoter extends Voter
{
    public const READ = 'ARTICLE_READ';

    public function __construct(
        private readonly SubscriptionRepository $subscriptions,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::READ === $attribute && $subject instanceof Article;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return $this->subscriptions->count([
            'user' => $user,
            'feed' => $subject->getFeed(),
            'enabled' => true,
        ]) > 0;
    }
}
