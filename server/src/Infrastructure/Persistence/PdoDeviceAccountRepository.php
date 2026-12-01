<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;

class PdoDeviceAccountRepository implements DeviceAccountRepositoryInterface
{
    private const COLUMNS = 'id, device_id, windows_sid, windows_name, user_id, mode, first_seen_at, last_seen_at';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function findById(int $id): ?DeviceAccount
    {
        $row = $this->connection->queryFirstRow(
            'SELECT ' . self::COLUMNS . ' FROM device_accounts WHERE id = %i',
            $id
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function findByDeviceAndSid(int $deviceId, string $windowsSid): ?DeviceAccount
    {
        $row = $this->connection->queryFirstRow(
            'SELECT ' . self::COLUMNS . ' FROM device_accounts WHERE device_id = %i AND windows_sid = %s',
            $deviceId,
            $windowsSid
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function recordSighting(int $deviceId, string $windowsSid, string $windowsName, int $now): DeviceAccount
    {
        // insertIgnore + update instead of one upsert: the unique key makes two concurrent first
        // sightings collapse into one row, and the update never touches mode or child.
        $this->connection->insertIgnore('device_accounts', [
            'device_id' => $deviceId,
            'windows_sid' => $windowsSid,
            'windows_name' => $windowsName,
            'user_id' => null,
            'mode' => DeviceAccount::MODE_UNASSIGNED,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);
        $fields = ['last_seen_at' => $now];
        if (trim($windowsName) !== '') {
            $fields['windows_name'] = $windowsName;
        }
        $this->connection->update(
            'device_accounts',
            $fields,
            'device_id = %i AND windows_sid = %s',
            $deviceId,
            $windowsSid
        );
        return $this->mustFind($deviceId, $windowsSid);
    }

    public function createTracked(
        int $deviceId,
        string $windowsSid,
        string $windowsName,
        string $userId,
        int $now
    ): DeviceAccount {
        $this->connection->insertIgnore('device_accounts', [
            'device_id' => $deviceId,
            'windows_sid' => $windowsSid,
            'windows_name' => $windowsName,
            'user_id' => $userId,
            'mode' => DeviceAccount::MODE_TRACKED,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);
        return $this->mustFind($deviceId, $windowsSid);
    }

    public function findByDevice(int $deviceId): array
    {
        $rows = $this->connection->query(
            'SELECT ' . self::COLUMNS . ' FROM device_accounts WHERE device_id = %i ORDER BY first_seen_at, id',
            $deviceId
        );
        return array_map($this->hydrate(...), $rows);
    }

    public function findUnassigned(): array
    {
        // tracked with no child = the child was removed: waiting for a decision again.
        $rows = $this->connection->query(
            'SELECT ' . self::COLUMNS . ' FROM device_accounts '
            . 'WHERE mode = \'unassigned\' OR (mode = \'tracked\' AND user_id IS NULL) '
            . 'ORDER BY first_seen_at, id'
        );
        return array_map($this->hydrate(...), $rows);
    }

    public function assign(int $id, string $userId): void
    {
        $this->connection->update(
            'device_accounts',
            ['user_id' => $userId, 'mode' => DeviceAccount::MODE_TRACKED],
            'id = %i',
            $id
        );
    }

    public function markUntracked(int $id): void
    {
        $this->connection->update(
            'device_accounts',
            ['user_id' => null, 'mode' => DeviceAccount::MODE_UNTRACKED],
            'id = %i',
            $id
        );
    }

    public function markUnassigned(int $id): void
    {
        $this->connection->update(
            'device_accounts',
            ['user_id' => null, 'mode' => DeviceAccount::MODE_UNASSIGNED],
            'id = %i',
            $id
        );
    }

    private function mustFind(int $deviceId, string $windowsSid): DeviceAccount
    {
        $account = $this->findByDeviceAndSid($deviceId, $windowsSid);
        if ($account === null) {
            throw new \LogicException('Device account vanished right after being written.');
        }
        return $account;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): DeviceAccount
    {
        return new DeviceAccount(
            (int) $row['id'],
            (int) $row['device_id'],
            (string) $row['windows_sid'],
            (string) $row['windows_name'],
            $row['user_id'] === null ? null : (string) $row['user_id'],
            (string) $row['mode'],
            (int) $row['first_seen_at'],
            (int) $row['last_seen_at']
        );
    }
}
