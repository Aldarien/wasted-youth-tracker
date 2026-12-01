<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Exception\EnrollmentTokenException;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\NonceStoreInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Security\SignatureVerifierInterface;
use Zieren\WYT\Domain\Security\SignedRequest;

/** POST /v1/enroll, docs/api/v1.md section 4.1. */
class EnrollDeviceService
{
    public function __construct(
        private readonly SignatureVerifierInterface $verifier,
        private readonly NonceGuard $nonces,
        private readonly EnrollmentTokenService $tokens,
        private readonly DeviceRepositoryInterface $devices,
        private readonly TransactionManagerInterface $transactions,
        private readonly Clock $clock
    ) {
    }

    /**
     * Proves possession of the new key, redeems the token and stores the key; one transaction, so
     * a failure (for example a duplicate key) leaves the token usable.
     *
     * @param string $rawPublicKey 32 raw bytes
     * @param string $publicKey the same key as unpadded base64url, as stored
     * @return int the new device id
     * @throws \Zieren\WYT\Domain\Security\SignatureException timestamp_out_of_window or bad_signature
     * @throws EnrollmentTokenException token_invalid or token_expired
     * @throws \Zieren\WYT\Domain\Exception\DeviceKeyAlreadyEnrolledException
     */
    public function enroll(
        SignedRequest $signed,
        string $token,
        string $rawPublicKey,
        string $publicKey,
        ?string $deviceName
    ): int {
        $this->verifier->verify($signed, $rawPublicKey);
        $this->nonces->assertFresh(NonceStoreInterface::ENROLLMENT_SCOPE, $signed);

        return (int) $this->transactions->run(function () use ($token, $publicKey, $deviceName): int {
            $deviceId = $this->tokens->redeem($token);
            $device = $this->devices->findById($deviceId);
            if ($device === null || $device->isRevoked() || $device->publicKey !== null) {
                throw new EnrollmentTokenException(EnrollmentTokenException::INVALID, 'Enrollment token is not valid.');
            }
            $this->devices->enroll($deviceId, $publicKey, $deviceName, $this->clock->now()->getTimestamp());
            return $deviceId;
        });
    }
}
