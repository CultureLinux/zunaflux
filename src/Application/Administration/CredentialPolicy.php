<?php

declare(strict_types=1);

namespace App\Application\Administration;

/** The rules every way of creating an account applies to an e-mail address and a password. */
final class CredentialPolicy
{
    public const MIN_PASSWORD_LENGTH = 12;

    /** @return string|null the translation key of the violation, null when the address is acceptable */
    public static function emailViolation(string $email): ?string
    {
        return false === filter_var($email, FILTER_VALIDATE_EMAIL) ? 'Saisissez une adresse e-mail valide.' : null;
    }

    /** @return string|null the translation key of the violation, null when the password is acceptable */
    public static function passwordViolation(string $password): ?string
    {
        return mb_strlen($password) < self::MIN_PASSWORD_LENGTH ? 'Le mot de passe doit contenir au moins 12 caractères.' : null;
    }
}
