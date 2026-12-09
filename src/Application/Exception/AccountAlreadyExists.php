<?php

declare(strict_types=1);

namespace App\Application\Exception;

/** An account is already registered for this e-mail address. */
final class AccountAlreadyExists extends \DomainException implements TranslatableException
{
    public function __construct()
    {
        parent::__construct('Un compte existe déjà pour cette adresse e-mail.');
    }

    public function getTranslationKey(): string
    {
        return $this->getMessage();
    }

    public function getTranslationParameters(): array
    {
        return [];
    }
}
