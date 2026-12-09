<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserPreferenceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PreferenceQuietHoursController extends AbstractController
{
    public function __construct(
        private readonly UserPreferenceRepository $preferences,
    ) {
    }

    #[Route('/preferences/quiet-hours', name: 'app_preferences_quiet_hours', methods: ['POST'])]
    public function __invoke(Request $request, EntityManagerInterface $em): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('quiet-hours', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $preference = $this->preferences->forUser($user);
        $clear = '1' === $request->request->getString('clear');
        $preference->update(
            [
                'quiet_start' => $clear ? '' : $request->request->getString('quiet_start'),
                'quiet_end' => $clear ? '' : $request->request->getString('quiet_end'),
            ],
        );
        $em->flush();
        $this->addFlash('success', $clear ? 'Silence nocturne désactivé.' : 'Plage de silence enregistrée.');

        return $this->redirectToRoute('app_preferences');
    }
}
