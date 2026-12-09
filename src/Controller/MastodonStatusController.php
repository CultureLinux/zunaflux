<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Mastodon\MastodonOAuthService;
use App\Application\Mastodon\MastodonApiException;
use App\Entity\MastodonAccount;
use App\Repository\ArticleRepository;
use App\Repository\MastodonAccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MastodonStatusController extends AbstractController
{
    use ResolvesOwnedEntities;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ArticleRepository $articles,
        private readonly MastodonAccountRepository $mastodonAccounts,
    ) {
    }

    #[Route('/api/articles/{id}/mastodon-status', name: 'app_api_article_mastodon_status', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function publish(
        string $id,
        Request $request,
        EntityManagerInterface $entityManager,
        MastodonOAuthService $mastodon,
        LoggerInterface $logger,
    ): JsonResponse {
        $user = $this->currentUser();
        $article = $this->readableArticle($id, $this->articles);
        if (!$this->isCsrfTokenValid('mastodon-status-'.$article->getId(), $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
        try {
            $payload = json_decode($request->getContent(), true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => $this->translator->trans('JSON invalide.')], Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($payload) || !isset($payload['status'], $payload['visibility']) || !is_string($payload['status']) || !is_string($payload['visibility'])) {
            return $this->json(['error' => $this->translator->trans('Publication Mastodon invalide.')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $account = $this->mastodonAccounts->findOneBy(['user' => $user]);
        if (!$account instanceof MastodonAccount) {
            return $this->json(['error' => $this->translator->trans('Connectez d’abord votre compte Mastodon.')], Response::HTTP_CONFLICT);
        }
        try {
            return $this->json(['url' => $mastodon->publish($account, $payload['status'], $payload['visibility'])]);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $this->translator->trans($exception->getMessage())], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (MastodonApiException $exception) {
            $logger->error('Mastodon publication rejected.', [
                'article_id' => (string) $article->getId(),
                'user_id' => (string) $user->getId(),
                'http_status' => $exception->getStatusCode(),
                'reason' => $exception->getMessage(),
            ]);
            if (Response::HTTP_UNAUTHORIZED === $exception->getStatusCode()) {
                $entityManager->remove($account);
                $entityManager->flush();

                return $this->json(
                    ['error' => $this->translator->trans('Votre connexion Mastodon a expiré. Reconnectez votre compte.')],
                    Response::HTTP_CONFLICT,
                );
            }

            return $this->json(['error' => $this->translator->trans('Mastodon a refusé la publication.')], Response::HTTP_BAD_GATEWAY);
        } catch (\RuntimeException $exception) {
            $logger->error('Mastodon publication failed.', [
                'article_id' => (string) $article->getId(),
                'user_id' => (string) $user->getId(),
                'exception_class' => $exception::class,
                'reason' => $exception->getMessage(),
            ]);

            return $this->json(['error' => $this->translator->trans($exception->getMessage())], Response::HTTP_BAD_GATEWAY);
        }
    }
}
