<?php

declare(strict_types=1);

namespace App\Application\Export;

use App\Application\Time\Clock;
use App\Application\Time\SystemClock;
use App\Entity\ArticleState;
use App\Entity\Category;
use App\Entity\ReadingDailyStat;
use App\Entity\SavedFilter;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Infrastructure\Export\StreamingZipArchive;
use App\Repository\ArticleStateRepository;
use App\Repository\CategoryRepository;
use App\Repository\ReadingDailyStatRepository;
use App\Repository\SavedFilterRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserPreferenceRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class UserExport
{
    public function __construct(
        private StreamingZipArchive $archive,
        private readonly UserPreferenceRepository $preferences,
        private readonly CategoryRepository $categories,
        private readonly SubscriptionRepository $subscriptions,
        private readonly SavedFilterRepository $savedFilters,
        private readonly ArticleStateRepository $articleStates,
        private readonly ReadingDailyStatRepository $dailyStats,
        private readonly TranslatorInterface $translator,
        private Clock $clock = new SystemClock(),
    ) {
    }

    /** @return array{filename: string, contents: string} */
    public function create(User $user): array
    {
        $preference = $this->preferences->findOneBy(['user' => $user]);
        $categories = $this->categories->findBy(['user' => $user], ['name' => 'ASC']);
        $subscriptions = $this->subscriptions->findBy(['user' => $user]);
        $filters = $this->savedFilters->findBy(['user' => $user]);
        $states = $this->articleStates->findBy(['user' => $user]);
        $stats = $this->dailyStats->findBy(['user' => $user]);
        $entries = [
            'manifest.json' => $this->json(['formatVersion' => 1, 'exportedAt' => $this->clock->now()->format(DATE_ATOM), 'application' => 'Zunaflux']),
            'profile.json' => $this->json(['email' => $user->getUserIdentifier()]),
            'preferences.json' => $this->json(
                $preference instanceof UserPreference ? [
                    'locale' => $preference->getLocale(),
                    'theme' => $preference->getTheme(),
                    'density' => $preference->getDensity(),
                    'fontScale' => $preference->getFontScale(),
                    'accent' => $preference->getAccent(),
                    'readMode' => $preference->getReadMode(),
                    'sidebarCollapsed' => $preference->isSidebarCollapsed(),
                    'timezone' => $preference->getTimezone(),
                ] : null,
            ),
            'categories.json' => $this->json(
                array_map(static fn (Category $category): array => ['id' => (string) $category->getId(), 'name' => $category->getName()], $categories),
            ),
            'subscriptions.json' => $this->json(
                array_map(
                    static fn (Subscription $subscription): array => [
                        'feedUrl' => $subscription->getFeed()->getCanonicalUrl(),
                        'title' => $subscription->getDisplayTitle(),
                        'enabled' => $subscription->isEnabled(),
                        'categoryId' => $subscription->getCategory() ? (string) $subscription->getCategory()->getId() : null,
                    ],
                    $subscriptions,
                ),
            ),
            'filters.json' => $this->json(
                array_map(static fn (SavedFilter $filter): array => ['name' => $filter->getName(), 'criteria' => $filter->getFilters()], $filters),
            ),
            'states.json' => $this->json(
                array_map(
                    static fn (ArticleState $state): array => [
                        'feedUrl' => $state->getArticle()->getFeed()->getCanonicalUrl(),
                        'articleUrl' => $state->getArticle()->getUrl(),
                        'isRead' => $state->isRead(),
                        'readAt' => $state->getReadAt()?->format(DATE_ATOM),
                        'isFavorite' => $state->isFavorite(),
                        'isSaved' => $state->isSaved(),
                    ],
                    $states,
                ),
            ),
            'statistics.json' => $this->json(
                array_map(
                    static fn (ReadingDailyStat $stat): array => [
                        'date' => $stat->getStatDate()->format('Y-m-d'),
                        'category' => $stat->getCategorySnapshot(),
                        'firstReads' => $stat->getFirstReads(),
                    ],
                    $stats,
                ),
            ),
            'README.txt' => $this->translator->trans('Format d’export Zunaflux v1.')
                ."\n".$this->translator->trans('Les états sont fournis à titre d’archive ; leur réimportation complète n’est pas prise en charge en v1.')."\n",
        ];

        return ['filename' => 'zunaflux-export-'.$this->clock->now()->format('Ymd').'.zip', 'contents' => $this->archive->create($entries)];
    }

    public function createOpml(User $user): string
    {
        $outlines = '';
        $categories = [];
        foreach ($this->subscriptions->findBy(['user' => $user]) as $subscription) {
            $outline = sprintf(
                '<outline type="rss" text="%s" xmlUrl="%s" />',
                htmlspecialchars($subscription->getDisplayTitle(), \ENT_XML1 | \ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($subscription->getFeed()->getCanonicalUrl(), \ENT_XML1 | \ENT_QUOTES, 'UTF-8'),
            );
            $category = $subscription->getCategory();
            if (null === $category) {
                $outlines .= '    '.$outline."\n";
            } else {
                $categories[$category->getName()][] = $outline;
            }
        }
        foreach ($categories as $name => $feeds) {
            $outlines .= sprintf("    <outline text=\"%s\">\n", htmlspecialchars($name, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'));
            foreach ($feeds as $feed) {
                $outlines .= '      '.$feed."\n";
            }
            $outlines .= "    </outline>\n";
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<opml version=\"2.0\"><head><title>Zunaflux</title></head><body>\n".$outlines."</body></opml>\n";
    }

    private function json(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n";
    }
}
