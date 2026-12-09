<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Notification\PushEndpoint;
use App\Application\Notification\NotificationDiagnostics;
use App\Application\Notification\NotificationCounter;
use App\Application\Notification\PushMessage;
use App\Application\Notification\PushDelivery;
use App\Entity\PushSubscription;
use App\Entity\User;
use App\Repository\PushSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminPushTestController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly PushSubscriptionRepository $pushSubscriptions,
    ) {
    }

    #[Route('/admin/push-test', name: 'app_admin_push_test', methods: ['POST'])]
    public function __invoke(
        Request $request,
        EntityManagerInterface $em,
        string $pushPrivateFile,
        string $pushSubject,
        NotificationDiagnostics $diagnostics,
        NotificationCounter $counter,
        PushMessage $messages,
        PushDelivery $delivery,
    ): JsonResponse {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        if (!$this->isCsrfTokenValid('push-subscription', $request->headers->get('X-CSRF-Token', ''))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $data = $request->toArray();
        } catch (\Symfony\Component\HttpFoundation\Exception\JsonException) {
            return $this->json(['error' => $this->translator->trans('Données invalides.')], 400);
        }
        $endpoint = $data['endpoint'] ?? null;
        if (!is_string($endpoint) || !PushEndpoint::isAllowed($endpoint)) {
            return $this->json(['error' => $this->translator->trans('Abonnement invalide.')], 400);
        }
        $subscription = $this->pushSubscriptions->findOneBy(['endpointHash' => hash('sha256', $endpoint, true)]);
        $user = $this->getUser();
        if (!$subscription instanceof PushSubscription || !$user instanceof User || !$subscription->getUser()->getId()->equals($user->getId())) {
            return $this->json(['error' => $this->translator->trans('Activez les notifications sur cet appareil.')], 404);
        }
        $fileReadable = is_file($pushPrivateFile) && is_readable($pushPrivateFile);
        if (!$fileReadable || '' === $pushSubject) {
            $diagnostics->configuration('test', $fileReadable, '' !== $pushSubject);

            return $this->json(['error' => $this->translator->trans('Notifications non configurées.')], 503);
        }
        $stage = 'initialisation';
        try {
            $factory = new Psr17Factory();
            $client = new Psr18Client(HttpClient::create(['max_redirects' => 0, 'timeout' => 10]), $factory, $factory);
            $push = new WebPush(['VAPID' => ['subject' => $pushSubject, 'pemFile' => $pushPrivateFile]], [], $client, $factory, $factory);
            $stage = 'envoi';
            $recipient = Subscription::create(
                [
                    'endpoint' => $endpoint,
                    'keys' => ['p256dh' => $subscription->getPublicKey(), 'auth' => $subscription->getAuthSecret()],
                    'contentEncoding' => 'aes128gcm',
                ],
            );
            $report = $push->sendOneNotification(
                $recipient,
                json_encode(['body' => $messages->test($request->getLocale()), 'tag' => 'zunaflux-test'], JSON_THROW_ON_ERROR),
            );
            $delivery->record($subscription, $report);
            $em->flush();
            if (!$report->isSuccess()) {
                $diagnostics->failure('test', $report);

                return $this->json(['error' => $this->translator->trans('La notification n’a pas pu être envoyée.')], 502);
            }
            $counter->recordAccepted();
        } catch (\Throwable $exception) {
            $subscription->recordResult('failed');
            $em->flush();
            $diagnostics->exception('test', $stage, $exception);

            return $this->json(['error' => $this->translator->trans('La notification n’a pas pu être envoyée.')], 502);
        }

        return $this->json(['ok' => true]);
    }
}
