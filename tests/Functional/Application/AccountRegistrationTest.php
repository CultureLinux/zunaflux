<?php

declare(strict_types=1);

namespace App\Tests\Functional\Application;

use App\Application\Administration\AccountRegistration;
use App\Application\Administration\CredentialPolicy;
use App\Application\Administration\UserAccountAdministration;
use App\Application\Exception\AccountAlreadyExists;
use App\Application\Exception\BusinessRuleViolation;
use App\Application\Exception\UserInputError;
use App\Entity\User;
use App\Tests\Support\RollbackKernelTestCase;

final class AccountRegistrationTest extends RollbackKernelTestCase
{
    public function testRegisteringCreatesAHashedAccountAndRefusesAnExistingAddress(): void
    {
        $email = 'registered-'.bin2hex(random_bytes(6)).'@Example.test';
        $service = self::getContainer()->get(AccountRegistration::class);

        self::assertTrue($service->register($email, 'a-long-enough-password'));
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['emailNormalized' => mb_strtolower($email)]);
        self::assertInstanceOf(User::class, $user);
        self::assertNotSame('a-long-enough-password', $user->getPassword());
        self::assertFalse($user->isAdmin());

        $this->expectException(AccountAlreadyExists::class);
        $service->register(mb_strtolower($email), 'another-long-password');
    }

    public function testTheCredentialPolicyIsSharedByEveryWayOfCreatingAnAccount(): void
    {
        self::assertNull(CredentialPolicy::emailViolation('someone@example.test'));
        self::assertSame('Saisissez une adresse e-mail valide.', CredentialPolicy::emailViolation('not-an-address'));
        self::assertNull(CredentialPolicy::passwordViolation(str_repeat('a', 12)));
        self::assertSame('Le mot de passe doit contenir au moins 12 caractères.', CredentialPolicy::passwordViolation(str_repeat('a', 11)));
    }

    public function testAnAdministratorCreatesAccountsAndTheLastAdministratorIsProtected(): void
    {
        $service = self::getContainer()->get(UserAccountAdministration::class);
        $email = 'created-'.bin2hex(random_bytes(6)).'@example.test';

        $beyondLimit = $service->create($email, 'a-long-enough-password', true);

        self::assertIsBool($beyondLimit);
        $created = $this->em->getRepository(User::class)->findOneBy(['emailNormalized' => $email]);
        self::assertInstanceOf(User::class, $created);
        self::assertTrue($created->isAdmin());

        try {
            $service->create('short-'.bin2hex(random_bytes(4)).'@example.test', 'short', false);
            self::fail('A short password must be refused.');
        } catch (UserInputError $error) {
            self::assertSame('Le mot de passe doit contenir au moins 12 caractères.', $error->getMessage());
        }

        // Demoting an administrator is allowed while another active one exists, and refused for the last one.
        $others = $this->scalar("SELECT COUNT(*) FROM app_user WHERE roles LIKE '%ROLE_ADMIN%' AND status = 'active' AND id != ?", [$created->getId()->toBinary()]);
        if (0 === $others) {
            $this->expectException(BusinessRuleViolation::class);
        }
        $service->update($created, true, false, null);
        self::assertFalse($created->isAdmin());
    }
}
