<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\User;

/**
 * The signed-in user as user-authored templates see it (`app.user`), e.g. for a signature.
 *
 * Templates never get the account itself: it carries the login name, password hash, roles and
 * identity-provider link, and the template sandbox refuses every access to it. Only the values
 * below are copied. Twig resolves getters case-insensitively, so `app.user.firstName` from
 * templates written before the sandbox keeps working.
 */
final readonly class TemplateUser
{
    public function __construct(
        private ?string $firstname,
        private ?string $lastname,
        private ?string $email,
        private ?\DateTimeImmutable $lastAction,
    ) {
    }

    public static function fromUser(User $user): self
    {
        return new self($user->getFirstname(), $user->getLastname(), $user->getEmail(), $user->getLastAction());
    }

    public function getFirstname(): ?string
    {
        return $this->firstname;
    }

    public function getLastname(): ?string
    {
        return $this->lastname;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    /**
     * End of the user's previous request: the value is written after each request
     * (LastActionSubscriber), so the current one is not included yet. Null if never recorded.
     */
    public function getLastAction(): ?\DateTimeImmutable
    {
        return $this->lastAction;
    }
}
