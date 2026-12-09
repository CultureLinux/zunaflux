<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\MastodonAccountRepository;
use App\Repository\PushExpiredNoticeRepository;
use App\Repository\PushSubscriptionRepository;
use App\Repository\UserPreferenceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PreferenceController extends AbstractController
{
    public function __construct(
        private readonly UserPreferenceRepository $preferences,
        private readonly MastodonAccountRepository $mastodonAccounts,
        private readonly PushSubscriptionRepository $pushSubscriptions,
        private readonly PushExpiredNoticeRepository $pushNotices,
    ) {
    }

    #[Route('/preferences', name: 'app_preferences', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em, string $pushPublicFile): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $preference = $this->preferences->forUser($user);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('preferences', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $preference->update(
                [
                    'locale' => $request->request->getString('locale'),
                    'theme' => $request->request->getString('theme'),
                    'density' => $request->request->getString('density'),
                    'fontScale' => $request->request->getString('font_scale'),
                    'accent' => $request->request->getString('accent'),
                    'readMode' => $request->request->getString('read_mode'),
                    'sidebarCollapsed' => '1' === $request->request->getString('sidebar_collapsed'),
                    'timezone' => $request->request->getString('timezone'),
                    'quiet_start' => $request->request->getString('quiet_start'),
                    'quiet_end' => $request->request->getString('quiet_end'),
                ],
            );
            $em->flush();
            $this->addFlash('success', 'Préférences enregistrées.');

            return $this->redirectToRoute('app_preferences');
        }

        return $this->render(
            'preference/index.html.twig',
            [
                'preference' => $preference,
                'mastodon_account' => $this->mastodonAccounts->findOneBy(['user' => $user]),
                'push_devices' => $this->pushSubscriptions->findBy(['user' => $user]),
                'push_notices' => $this->pushNotices->findBy(['user' => $user], ['expiredAt' => 'DESC']),
                'push_public_key' => is_file($pushPublicFile) && is_readable($pushPublicFile) ? trim((string) file_get_contents($pushPublicFile)) : '',
            ],
        );
    }
}
