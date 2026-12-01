<?php

namespace Zieren\WYT\Domain\Entity;

/** The stored side of an enrollment token: only the hash of the secret is ever kept. */
final class EnrollmentToken
{
    public function __construct(
        public readonly string $tokenHash,
        public readonly int $deviceId,
        public readonly int $createdAt,
        public readonly int $expiresAt,
        public readonly ?int $usedAt = null
    ) {
    }
}
