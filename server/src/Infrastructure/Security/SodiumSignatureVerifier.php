<?php

namespace Zieren\WYT\Infrastructure\Security;

use InvalidArgumentException;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Domain\Security\SignatureVerifierInterface;
use Zieren\WYT\Domain\Security\SignedRequest;

final class SodiumSignatureVerifier implements SignatureVerifierInterface
{
    public const WINDOW_SECONDS = 300;

    public function __construct(private readonly Clock $clock)
    {
    }

    public function verify(SignedRequest $request, string $publicKey): void
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('Ed25519 public key must be 32 raw bytes.');
        }

        $now = $this->clock->now()->getTimestamp();
        if (abs($now - $request->timestampSeconds()) > self::WINDOW_SECONDS) {
            throw new SignatureException(
                SignatureException::TIMESTAMP_OUT_OF_WINDOW,
                'Request timestamp is outside the allowed ' . self::WINDOW_SECONDS . ' second window.',
                $now
            );
        }

        if (!sodium_crypto_sign_verify_detached($request->signature, $request->canonical(), $publicKey)) {
            throw new SignatureException(SignatureException::BAD_SIGNATURE, 'Signature does not verify.');
        }
    }
}
