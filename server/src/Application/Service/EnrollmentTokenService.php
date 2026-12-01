<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\EnrollmentToken;
use Zieren\WYT\Domain\Exception\EnrollmentTokenException;
use Zieren\WYT\Domain\Repository\EnrollmentTokenRepositoryInterface;
use Zieren\WYT\Domain\Security\Base64Url;

/**
 * Issues and redeems one-time device enrollment tokens (docs/api/v1.md section 4.1).
 *
 * The secret is 32 random bytes, base64url encoded. Only its SHA-256 hash is stored, so a
 * database leak does not allow enrolling a device. Tokens are valid for 24 hours.
 */
class EnrollmentTokenService
{
    public const TTL_SECONDS = 86400;
    public const TOKEN_BYTES = 32;
    private const MAX_TOKEN_LENGTH = 128;

    public function __construct(
        private readonly EnrollmentTokenRepositoryInterface $tokens,
        private readonly Clock $clock
    ) {
    }

    /** Returns the secret. It exists only in this return value; show it once and drop it. */
    public function issue(int $deviceId): string
    {
        $token = Base64Url::encode(random_bytes(self::TOKEN_BYTES));
        $now = $this->clock->now()->getTimestamp();
        $this->tokens->add(new EnrollmentToken(self::hash($token), $deviceId, $now, $now + self::TTL_SECONDS));
        return $token;
    }

    /**
     * Validates and burns a token, returning the device it enrolls. Call inside a transaction
     * together with storing the key, so a failed enrollment does not burn the token.
     *
     * @throws EnrollmentTokenException token_invalid (unknown or already used) or token_expired
     */
    public function redeem(string $token): int
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw new EnrollmentTokenException(EnrollmentTokenException::INVALID, 'Enrollment token is not valid.');
        }
        $hash = self::hash($token);
        $stored = $this->tokens->findByHash($hash, true);
        if ($stored === null || $stored->usedAt !== null) {
            throw new EnrollmentTokenException(EnrollmentTokenException::INVALID, 'Enrollment token is not valid.');
        }
        $now = $this->clock->now()->getTimestamp();
        if ($now >= $stored->expiresAt) {
            throw new EnrollmentTokenException(EnrollmentTokenException::EXPIRED, 'Enrollment token has expired.');
        }
        $this->tokens->markUsed($hash, $now);
        return $stored->deviceId;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
