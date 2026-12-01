<?php

namespace Zieren\WYT\Domain\Entity;

/**
 * A Windows account seen on a device. The child is resolved from (device, SID), see
 * docs/api/v1.md section 2. One Windows account must belong to one child.
 */
final class DeviceAccount
{
    public const MODE_TRACKED = 'tracked';
    public const MODE_UNTRACKED = 'untracked';
    public const MODE_UNASSIGNED = 'unassigned';

    public function __construct(
        public readonly ?int $id,
        public readonly int $deviceId,
        public readonly string $windowsSid,
        public readonly string $windowsName,
        public readonly ?string $userId,
        public readonly string $mode,
        public readonly int $firstSeenAt,
        public readonly int $lastSeenAt
    ) {
    }

    /**
     * The mode that applies: a tracked account whose child was removed (user_id NULL) is
     * unassigned again, so a parent decides anew.
     */
    public function effectiveMode(): string
    {
        return $this->mode === self::MODE_TRACKED && $this->userId === null
            ? self::MODE_UNASSIGNED
            : $this->mode;
    }

    public function isTracked(): bool
    {
        return $this->effectiveMode() === self::MODE_TRACKED;
    }

    public function isUntracked(): bool
    {
        return $this->effectiveMode() === self::MODE_UNTRACKED;
    }

    public function isUnassigned(): bool
    {
        return $this->effectiveMode() === self::MODE_UNASSIGNED;
    }
}
