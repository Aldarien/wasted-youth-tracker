<?php

namespace Zieren\WYT\Domain\Repository;

interface NonceStoreInterface
{
    /** Device id used for requests that have no device yet (/v1/enroll). */
    public const ENROLLMENT_SCOPE = 0;

    /**
     * Atomically records a nonce for a device until `$expiresAt` (Unix seconds); expired entries
     * are purged first.
     *
     * @return bool false when the nonce was already recorded and is still live (a replay)
     */
    public function remember(int $deviceId, string $nonce, int $expiresAt, int $now): bool;
}
