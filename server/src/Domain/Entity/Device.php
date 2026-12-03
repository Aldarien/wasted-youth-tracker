<?php

namespace Zieren\WYT\Domain\Entity;

use Zieren\WYT\Domain\Security\Base64Url;

/**
 * One enrolled (or about to be enrolled) machine. Household-level: not tied to one child.
 * `defaultUserId` is the interim child mapping used until account mapping (P1-6) exists.
 */
final class Device
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    public function __construct(
        public readonly ?int $id,
        public readonly string $name,
        /** Unpadded base64url Ed25519 public key; null until the device has enrolled. */
        public readonly ?string $publicKey,
        public readonly ?string $defaultUserId,
        public readonly int $createdAt,
        public readonly ?int $enrolledAt = null,
        public readonly ?int $lastSeenAt = null,
        public readonly ?int $revokedAt = null,
        /** The version the client last reported (X-WYT-Client-Version); null until it has. */
        public readonly ?string $clientVersion = null,
        /** The client version a parent approved for this PC to install by itself. */
        public readonly ?string $updateVersion = null
    ) {
    }

    /** True when this device reported a version and it is older than $latest (the installer on offer). */
    public function isOlderThan(?string $latest): bool
    {
        return $latest !== null && $this->clientVersion !== null && version_compare($this->clientVersion, $latest, '<');
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function status(): string
    {
        return match (true) {
            $this->revokedAt !== null => self::STATUS_REVOKED,
            $this->publicKey === null => self::STATUS_PENDING,
            default => self::STATUS_ACTIVE,
        };
    }

    /** Raw 32-byte key for sodium, or null when pending or undecodable. */
    public function rawPublicKey(): ?string
    {
        return $this->publicKey === null ? null : Base64Url::decode($this->publicKey);
    }
}
