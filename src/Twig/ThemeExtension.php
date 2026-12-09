<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Entity\UserPreference;
use App\Repository\UserPreferenceRepository;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ThemeExtension extends AbstractExtension
{
    public function __construct(
        private readonly UserPreferenceRepository $preferences,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('user_theme', $this->theme(...)), new TwigFunction('user_accent', $this->accent(...))];
    }

    public function accent(?User $user): string
    {
        if (!$user instanceof User) {
            return 'cyan';
        }
        $preference = $this->preferences->findOneBy(['user' => $user]);

        return $preference instanceof UserPreference ? $preference->getAccent() : 'cyan';
    }

    public function theme(?User $user): string
    {
        if (!$user instanceof User) {
            return 'system';
        }
        $preference = $this->preferences->findOneBy(['user' => $user]);

        return $preference instanceof UserPreference ? $preference->getTheme() : 'system';
    }
}
