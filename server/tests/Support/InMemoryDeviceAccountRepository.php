<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;

final class InMemoryDeviceAccountRepository implements DeviceAccountRepositoryInterface
{
    /** @var array<int, DeviceAccount> */
    private array $rows = [];
    private int $nextId = 1;

    public function findById(int $id): ?DeviceAccount
    {
        return $this->rows[$id] ?? null;
    }

    public function findByDeviceAndSid(int $deviceId, string $windowsSid): ?DeviceAccount
    {
        foreach ($this->rows as $row) {
            if ($row->deviceId === $deviceId && $row->windowsSid === $windowsSid) {
                return $row;
            }
        }
        return null;
    }

    public function recordSighting(int $deviceId, string $windowsSid, string $windowsName, int $now): DeviceAccount
    {
        $existing = $this->findByDeviceAndSid($deviceId, $windowsSid);
        if ($existing === null) {
            return $this->store(null, $deviceId, $windowsSid, $windowsName, null, DeviceAccount::MODE_UNASSIGNED, $now, $now);
        }
        return $this->store(
            $existing->id,
            $deviceId,
            $windowsSid,
            trim($windowsName) !== '' ? $windowsName : $existing->windowsName,
            $existing->userId,
            $existing->mode,
            $existing->firstSeenAt,
            $now
        );
    }

    public function createTracked(
        int $deviceId,
        string $windowsSid,
        string $windowsName,
        string $userId,
        int $now
    ): DeviceAccount {
        return $this->findByDeviceAndSid($deviceId, $windowsSid)
            ?? $this->store(null, $deviceId, $windowsSid, $windowsName, $userId, DeviceAccount::MODE_TRACKED, $now, $now);
    }

    public function findByDevice(int $deviceId): array
    {
        return array_values(array_filter($this->rows, fn (DeviceAccount $a): bool => $a->deviceId === $deviceId));
    }

    public function findUnassigned(): array
    {
        return array_values(array_filter($this->rows, fn (DeviceAccount $a): bool => $a->isUnassigned()));
    }

    public function assign(int $id, string $userId): void
    {
        $this->change($id, $userId, DeviceAccount::MODE_TRACKED);
    }

    public function markUntracked(int $id): void
    {
        $this->change($id, null, DeviceAccount::MODE_UNTRACKED);
    }

    public function markUnassigned(int $id): void
    {
        $this->change($id, null, DeviceAccount::MODE_UNASSIGNED);
    }

    private function change(int $id, ?string $userId, string $mode): void
    {
        $a = $this->rows[$id];
        $this->store($id, $a->deviceId, $a->windowsSid, $a->windowsName, $userId, $mode, $a->firstSeenAt, $a->lastSeenAt);
    }

    private function store(
        ?int $id,
        int $deviceId,
        string $sid,
        string $name,
        ?string $userId,
        string $mode,
        int $first,
        int $last
    ): DeviceAccount {
        $id ??= $this->nextId++;
        return $this->rows[$id] = new DeviceAccount($id, $deviceId, $sid, $name, $userId, $mode, $first, $last);
    }
}
