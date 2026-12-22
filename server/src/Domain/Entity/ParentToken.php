<?php

namespace Zieren\WYT\Domain\Entity;

use Zieren\WYT\Domain\Security\TokenLevel;

/** A parent's access token for the API: only the hash of the secret is ever kept. */
final class ParentToken
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $parentId,
        public readonly string $name,
        public readonly TokenLevel $level,
        public readonly string $tokenHash,
        public readonly int $createdAt,
        public readonly int $expiresAt,
        public readonly ?int $lastUsedAt = null,
        public readonly ?int $revokedAt = null,
        /** The owner's username; filled in when read from storage. */
        public readonly ?string $parentName = null
    ) {
    }

    public function isUsable(int $now): bool
    {
        return $this->revokedAt === null && $now < $this->expiresAt;
    }
}
