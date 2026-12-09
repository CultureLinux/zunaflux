<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Administration\AccountRegistration;
use App\Application\Administration\CredentialPolicy;
use App\Application\Administration\RegistrationLimit;
use App\Application\Exception\AccountAlreadyExists;
use App\Application\Installation\CreateInitialAdministrator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class SecurityController extends AbstractController
{
    #[Route('/setup', name: 'app_setup', methods: ['GET', 'POST'])]
    public function setup(
        Request $request,
        CreateInitialAdministrator $initialAdministrator,
        #[Autowire('%app.setup_token%')] string $setupToken,
    ): Response {
        if (!$initialAdministrator->isRequired()) {
            throw $this->createNotFoundException();
        }
        $tokenRequired = '' !== $setupToken;

        if ($request->isMethod('GET')) {
            return $this->render('security/setup.html.twig', ['data' => [], 'errors' => [], 'tokenRequired' => $tokenRequired]);
        }

        if (!$this->isCsrfTokenValid('initial-setup', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de formulaire invalide.');
        }

        $data = [
            'email' => trim($request->request->getString('email')),
        ];
        $password = $request->request->getString('password');
        $errors = [];
        // When ZUNAFLUX_SETUP_TOKEN is set, whoever reaches /setup first still needs the secret.
        if ($tokenRequired && !hash_equals($setupToken, $request->request->getString('setup_token'))) {
            $errors['setup_token'] = 'Jeton d’installation invalide.';
        }
        if (null !== $violation = CredentialPolicy::emailViolation($data['email'])) {
            $errors['email'] = $violation;
        }
        if (null !== $violation = CredentialPolicy::passwordViolation($password)) {
            $errors['password'] = $violation;
        }
        if ([] !== $errors) {
            return $this->render('security/setup.html.twig', ['data' => $data, 'errors' => $errors, 'tokenRequired' => $tokenRequired], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        if (!$initialAdministrator->create($data['email'], $password)) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', 'Administrateur créé. Vous pouvez maintenant vous connecter.');

        return $this->redirectToRoute('app_login');
    }

    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(
        Request $request,
        AccountRegistration $registration,
        bool $publicRegistration,
        RegistrationLimit $registrationLimit,
        #[Autowire(service: 'limiter.register')] RateLimiterFactoryInterface $registerLimiter,
    ): Response {
        if (!$publicRegistration) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('GET')) {
            if ($registrationLimit->isFull()) {
                return $this->render('security/registration_full.html.twig', [], new Response(status: Response::HTTP_FORBIDDEN));
            }

            return $this->render('security/register.html.twig');
        }

        if (!$this->isCsrfTokenValid('register', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de formulaire invalide.');
        }

        $email = trim((string) $request->request->get('email'));
        $password = (string) $request->request->get('password');

        $violation = CredentialPolicy::emailViolation($email) ?? CredentialPolicy::passwordViolation($password);
        if (null !== $violation) {
            $this->addFlash('error', $violation);

            return $this->redirectToRoute('app_register');
        }

        // Counted once the submission is well-formed, so typos do not exhaust the quota.
        if (!$registerLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $this->addFlash('error', 'Trop de tentatives d’inscription depuis cette connexion. Réessayez plus tard.');

            return $this->render('security/register.html.twig', [], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }

        try {
            $created = $registration->register($email, $password);
        } catch (AccountAlreadyExists $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_register');
        }
        if (!$created) {
            return $this->render('security/registration_full.html.twig', [], new Response(status: Response::HTTP_FORBIDDEN));
        }

        $this->addFlash('success', 'Votre compte est créé. Vous pouvez maintenant vous connecter.');

        return $this->redirectToRoute('app_login');
    }

    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('This route is intercepted by Symfony Security.');
    }
}
