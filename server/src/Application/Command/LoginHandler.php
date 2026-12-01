<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Exception\InvalidCredentialsException;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;
use Zieren\WYT\Domain\Security\PasswordHasherInterface;

final class LoginHandler
{
    private ?string $decoyHash = null;

    public function __construct(
        private readonly ParentRepositoryInterface $parents,
        private readonly PasswordHasherInterface $hasher,
        private readonly ParentSessionInterface $session
    ) {
    }

    /** @throws InvalidCredentialsException for an unknown user and a wrong password alike */
    public function __invoke(LoginCommand $command): void
    {
        $parent = $this->parents->findByUsername(trim($command->username));

        // Verify against a decoy hash for unknown users so both failures cost about the same.
        if ($parent === null) {
            $this->decoyHash ??= $this->hasher->hash('decoy-password');
        }
        $hash = $parent !== null ? $parent->passwordHash : (string) $this->decoyHash;
        $valid = $this->hasher->verify($command->password, $hash);
        if ($parent === null || $parent->id === null || !$valid) {
            throw new InvalidCredentialsException();
        }

        if ($this->hasher->needsRehash($parent->passwordHash)) {
            $this->parents->updatePasswordHash($parent->id, $this->hasher->hash($command->password));
        }
        $this->session->login($parent->id);
    }
}
