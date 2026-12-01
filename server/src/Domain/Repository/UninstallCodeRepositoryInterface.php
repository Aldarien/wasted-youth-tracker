<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\UninstallCode;

interface UninstallCodeRepositoryInterface
{
    /** Stores the code of a device, replacing any earlier one (resets attempts and use). */
    public function save(UninstallCode $code): void;

    /** @param bool $forUpdate lock the row; only meaningful inside a transaction */
    public function find(int $deviceId, bool $forUpdate = false): ?UninstallCode;

    public function recordFailure(int $deviceId): void;

    public function markUsed(int $deviceId, int $now): void;
}
