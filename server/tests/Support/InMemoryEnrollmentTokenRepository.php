<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Entity\EnrollmentToken;
use Zieren\WYT\Domain\Repository\EnrollmentTokenRepositoryInterface;

final class InMemoryEnrollmentTokenRepository implements EnrollmentTokenRepositoryInterface
{
    /** @var array<string, EnrollmentToken> */
    public array $tokens = [];

    public function add(EnrollmentToken $token): void
    {
        $this->tokens[$token->tokenHash] = $token;
    }

    public function findByHash(string $tokenHash, bool $forUpdate = false): ?EnrollmentToken
    {
        return $this->tokens[$tokenHash] ?? null;
    }

    public function markUsed(string $tokenHash, int $now): void
    {
        $t = $this->tokens[$tokenHash];
        $this->tokens[$tokenHash] = new EnrollmentToken($t->tokenHash, $t->deviceId, $t->createdAt, $t->expiresAt, $now);
    }
}
