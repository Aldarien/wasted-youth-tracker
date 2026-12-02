<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\DeviceAccount;

interface DeviceAccountRepositoryInterface
{
    public function findById(int $id): ?DeviceAccount;

    public function findByDeviceAndSid(int $deviceId, string $windowsSid): ?DeviceAccount;

    /**
     * Records that the account was seen: creates an `unassigned` row on first sight, otherwise
     * refreshes last_seen_at and the display name (a blank name never overwrites a known one).
     * Never changes mode or child. Returns the stored row.
     */
    public function recordSighting(int $deviceId, string $windowsSid, string $windowsName, int $now): DeviceAccount;

    /**
     * Creates a row that is already mapped to a child, or returns the existing one unchanged.
     * Used to turn the legacy device-level default child into a mapping on first sight.
     */
    public function createTracked(
        int $deviceId,
        string $windowsSid,
        string $windowsName,
        string $userId,
        int $now
    ): DeviceAccount;

    /** @return list<DeviceAccount> accounts of one device, oldest first */
    public function findByDevice(int $deviceId): array;

    /** @return list<DeviceAccount> accounts waiting for a decision, oldest first */
    public function findUnassigned(): array;

    /** Maps the account to a child (mode tracked). */
    public function assign(int $id, string $userId): void;

    /** Parent / not recorded: no child, nothing recorded, no limits. */
    public function markUntracked(int $id): void;

    /** Back to waiting for a decision (child cleared). */
    public function markUnassigned(int $id): void;
}
