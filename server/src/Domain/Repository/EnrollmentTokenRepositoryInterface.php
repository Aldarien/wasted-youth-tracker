<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\EnrollmentToken;

interface EnrollmentTokenRepositoryInterface
{
    public function add(EnrollmentToken $token): void;

    /** @param bool $forUpdate lock the row; only meaningful inside a transaction */
    public function findByHash(string $tokenHash, bool $forUpdate = false): ?EnrollmentToken;

    public function markUsed(string $tokenHash, int $now): void;
}
