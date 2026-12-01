<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\NonceStoreInterface;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Domain\Security\SignedRequest;

/**
 * Step 5 of docs/api/v1.md section 3.3: reject a nonce a device has already used in the window.
 * Call only after the signature verified, so unauthenticated requests cannot fill the store.
 */
class NonceGuard
{
    public const WINDOW_SECONDS = 300;

    public function __construct(
        private readonly NonceStoreInterface $nonces,
        private readonly Clock $clock
    ) {
    }

    /** @throws SignatureException nonce_replayed */
    public function assertFresh(int $deviceId, SignedRequest $request): void
    {
        $remembered = $this->nonces->remember(
            $deviceId,
            $request->nonce,
            $request->timestampSeconds() + self::WINDOW_SECONDS,
            $this->clock->now()->getTimestamp()
        );
        if (!$remembered) {
            throw new SignatureException(SignatureException::NONCE_REPLAYED, 'Nonce was already used.');
        }
    }
}
