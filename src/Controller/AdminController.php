<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Administration\AdminStatistics;
use App\Application\Administration\DeleteUserAccount;
use App\Application\Administration\FeedAdministration;
use App\Application\Administration\RegistrationLimit;
use App\Application\Administration\UserAccountAdministration;
use App\Application\Exception\BusinessRuleViolation;
use App\Application\Exception\UserInputError;
use App\Application\Feed\FeedSyncRunService;
use App\Entity\Feed;
use App\Entity\FeedIncident;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Repository\FeedIncidentOccurrenceRepository;
use App\Repository\FeedIncidentRepository;
use App\Repository\FeedRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserPreferenceRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Uid\Uuid;

final class AdminController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly FeedRepository $feeds,
        private readonly SubscriptionRepository $subscriptions,
        private readonly FeedIncidentRepository $incidents,
        private readonly FeedIncidentOccurrenceRepository $incidentOccurrences,
        private readonly UserPreferenceRepository $preferences,
    ) {
    }

    #[Route('/admin/feeds/{id}/delete', name: 'app_admin_feed_delete', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function deleteFeed(string $id, Request $r, FeedAdministration $feedAdministration): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        try {
            $feed = $this->feeds->find(Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            $feed = null;
        }
        if (!$feed instanceof Feed) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('delete-feed-'.$id, $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $scope = $r->request->getString('scope');
        if (!in_array($scope, [FeedAdministration::SCOPE_INCIDENT, FeedAdministration::SCOPE_UNUSED], true)) {
            throw $this->createAccessDeniedException();
        }
        try {
            $feedAdministration->delete($feed, $scope);
        } catch (BusinessRuleViolation $violation) {
            throw new ConflictHttpException($violation->getMessage(), $violation);
        }
        $this->addFlash('success', 'Flux et données associées supprimés pour tous les comptes.');

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin', name: 'app_admin', methods: ['GET'])]
    public function index(Request $r, RegistrationLimit $registrationLimit, AdminStatistics $statistics): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $users = $this->users->findBy([], ['createdAt' => 'DESC']);
        $requestedUser = $r->query->getString('stats_user');
        $statsUser = null;
        if ('' !== $requestedUser && 'all' !== $requestedUser) {
            $statsUser = Uuid::isValid($requestedUser) ? $this->users->find(Uuid::fromString($requestedUser)) : null;
            if (!$statsUser instanceof User) {
                throw $this->createNotFoundException();
            }
        }
        $perAccount = $statistics->subscriptionsPerAccount();
        $quotaCounts = [];
        foreach ($users as $user) {
            $quotaCounts[(string) $user->getId()] = $perAccount[(string) $user->getId()] ?? 0;
        }
        $syncTargets = $statistics->syncTargets();
        $worker = $statistics->worker();
        $incidentTimezone = 'Europe/Paris';
        $currentUser = $this->getUser();
        if ($currentUser instanceof User) {
            $preference = $this->preferences->findOneBy(['user' => $currentUser]);
            if ($preference instanceof UserPreference) {
                $incidentTimezone = $preference->getTimezone();
            }
        }
        $incidents = $this->incidents->findOpen();

        return $this->render(
            'admin/index.html.twig',
            [
                'users' => $users,
                'statsUser' => $statsUser,
                'quotaCounts' => $quotaCounts,
                'stats' => $statistics->activity($statsUser),
                'registrationLimit' => $registrationLimit->effectiveLimit(),
                'registrationLimitLocked' => null !== $registrationLimit->environmentLimit(),
                'unusedFeeds' => $this->feeds->findUnused(),
                'incidents' => $incidents,
                'incidentHistory' => $this->incidentOccurrences->historyOf($incidents),
                'feedCount' => $this->feeds->count([]),
                'subscriptionCount' => $this->subscriptions->count([]),
                'syncCategories' => $syncTargets['categories'],
                'syncFeeds' => $syncTargets['feeds'],
                'queueCount' => $worker['queueCount'],
                'workerActive' => $worker['workerActive'],
                'incidentTimezone' => $incidentTimezone,
            ],
        );
    }

    #[Route('/admin/registration-limit', name: 'app_admin_registration_limit', methods: ['POST'])]
    public function registrationLimit(Request $r, RegistrationLimit $limit): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        if (!$this->isCsrfTokenValid('registration-limit', $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (null !== $limit->environmentLimit()) {
            throw $this->createAccessDeniedException('La limite est définie par l’environnement.');
        }
        $value = $r->request->getString('account_limit');
        try {
            if ('' !== $value && (!ctype_digit($value) || (string) (int) $value !== $value)) {
                throw new UserInputError('Saisissez un entier positif.');
            }
            $limit->update('' === $value ? null : (int) $value);
            $this->addFlash('success', 'Limite d’inscriptions enregistrée.');
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_admin', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/admin/incidents/{id}/retry', name: 'app_admin_incident_retry', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function retry(
        string $id,
        Request $r,
        FeedSyncRunService $syncRuns,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        try {
            $incident = $this->incidents->find(Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            $incident = null;
        }
        if (!$incident instanceof FeedIncident) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('retry-incident-'.$id, $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (null !== $incident->getAcknowledgedAt()) {
            throw new ConflictHttpException('Cet incident n’est plus ouvert.');
        }
        // The collection runs in the worker; the dialog follows it through the sync run and the
        // handler drops the incident as soon as the collection succeeds.
        $run = $syncRuns->start([$incident->getFeed()->getId()], clearIncident: true);
        if ('application/json' === $r->headers->get('Accept')) {
            return $this->json(['runId' => (string) $run], Response::HTTP_ACCEPTED);
        }
        $this->addFlash('success', 'Nouvelle collecte placée en file. L’incident sera supprimé si elle réussit.');

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/users/{id}', name: 'app_admin_user_update', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function update(string $id, Request $r, UserAccountAdministration $accounts): Response
    {
        try {
            $u = $this->users->find(Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            $u = null;
        }
        if (!$u instanceof User) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('admin-user-'.$id, $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $limit = $r->request->getString('subscription_limit');
        try {
            $accounts->update($u, '1' === $r->request->getString('enabled'), '1' === $r->request->getString('admin'), '' === $limit ? null : (int) $limit);
        } catch (BusinessRuleViolation $violation) {
            $this->addFlash('error', $violation->getMessage());
        }

        return $this->redirectToRoute('app_admin');
    }

    /**
     * Impersonation is decided here, after the CSRF check, and never by a query parameter:
     * a link must not be able to switch an administrator into another account.
     */
    #[Route('/admin/users/{id}/impersonate', name: 'app_admin_user_impersonate', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function impersonate(string $id, Request $r, TokenStorageInterface $tokens): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $u = Uuid::isValid($id) ? $this->users->find(Uuid::fromString($id)) : null;
        if (!$u instanceof User || !$u->isActive()) {
            throw $this->createNotFoundException();
        }
        $current = $this->getUser();
        $original = $tokens->getToken();
        if (
            !$current instanceof User
            || null === $original
            || $original instanceof SwitchUserToken
            || $current->getId()->equals($u->getId())
            || $u->isAdmin()
            || !$this->isCsrfTokenValid('impersonate-user-'.$id, $r->request->getString('_token'))
        ) {
            throw $this->createAccessDeniedException();
        }
        $tokens->setToken(new SwitchUserToken($u, 'main', $u->getRoles(), $original, $r->getUri()));

        return $this->redirectToRoute('app_articles');
    }

    #[Route('/admin/users', name: 'app_admin_user_create', methods: ['POST'])]
    public function createUser(Request $r, UserAccountAdministration $accounts, LoggerInterface $logger): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        if (!$this->isCsrfTokenValid('admin-user-create', $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $beyondLimit = $accounts->create($r->request->getString('email'), $r->request->getString('password'), '1' === $r->request->getString('admin'));
            $this->addFlash($beyondLimit ? 'warning' : 'success', $beyondLimit ? 'Compte créé malgré la limite d’inscriptions.' : 'Compte créé.');
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'Un compte existe déjà pour cette adresse e-mail.');
        } catch (\Throwable $e) {
            $logger->error('Admin user creation failed.', ['exception' => $e]);
            $this->addFlash('error', 'Le compte n’a pas pu être créé.');
        }

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/impersonation/exit', name: 'app_impersonation_exit', methods: ['POST'])]
    public function exitImpersonation(Request $r, TokenStorageInterface $tokens): Response
    {
        if (!$this->isCsrfTokenValid('exit-impersonation', $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $token = $tokens->getToken();
        if ($token instanceof SwitchUserToken) {
            $tokens->setToken($token->getOriginalToken());
        }

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/incidents/{id}/acknowledge', name: 'app_admin_incident_acknowledge', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function acknowledge(string $id, Request $r, FeedAdministration $feedAdministration): Response
    {
        try {
            $incident = $this->incidents->find(Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            $incident = null;
        }
        if (!$incident instanceof FeedIncident) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('incident-'.$id, $r->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $feedAdministration->acknowledge($incident);

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/users/{id}/delete', name: 'app_admin_user_delete', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    public function delete(string $id, Request $r, DeleteUserAccount $deletion): Response
    {
        try {
            $u = $this->users->find(Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            $u = null;
        }
        if (!$u instanceof User) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('delete-user-'.$id, $r->request->getString('_token')) || 'SUPPRIMER' !== $r->request->getString('confirmation')) {
            throw $this->createAccessDeniedException();
        }
        if ($this->getUser() instanceof User && $this->getUser()->getId()->equals($u->getId())) {
            throw $this->createAccessDeniedException('Un administrateur ne peut pas supprimer son propre compte.');
        }
        try {
            $deletion->delete($u);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_admin');
        }
        $this->addFlash('success', 'Compte et données privées supprimés.');

        return $this->redirectToRoute('app_admin');
    }
}
