<?php

namespace Zieren\WYT\Domain\Repository;

interface BatchKeyStoreInterface
{
    /**
     * Atomically claims an idempotency key for a device until `$expiresAt` (Unix seconds); expired
     * keys are purged first. Call inside the transaction that records the batch: if that rolls
     * back the claim goes with it, so a retry is not mistaken for a replay.
     *
     * @return bool false when the key was already claimed and is still live (a replayed batch)
     */
    public function claim(int $deviceId, string $key, int $expiresAt, int $now): bool;
}
