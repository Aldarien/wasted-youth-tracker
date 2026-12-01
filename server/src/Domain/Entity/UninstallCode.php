<?php

namespace Zieren\WYT\Domain\Entity;

/**
 * The stored side of a parent-issued uninstall code (docs/client-installer.md): only a hash is
 * kept, one row per device (issuing a new code replaces the old one).
 */
final class UninstallCode
{
    public function __construct(
        public readonly int $deviceId,
        public readonly string $codeHash,
        public readonly int $createdAt,
        public readonly int $expiresAt,
        public readonly int $failedAttempts = 0,
        public readonly ?int $usedAt = null
    ) {
    }
}
