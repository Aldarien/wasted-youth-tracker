<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use PDOException;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Exception\DeviceKeyAlreadyEnrolledException;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

class PdoDeviceRepository implements DeviceRepositoryInterface
{
    private const COLUMNS = 'id, name, public_key, default_user_id, created_at, enrolled_at, last_seen_at, revoked_at, client_version, update_version';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function add(Device $device): Device
    {
        $this->connection->insert('devices', [
            'name' => $device->name,
            'public_key' => $device->publicKey,
            'default_user_id' => $device->defaultUserId,
            'created_at' => $device->createdAt,
            'enrolled_at' => $device->enrolledAt,
            'last_seen_at' => $device->lastSeenAt,
            'revoked_at' => $device->revokedAt,
            'client_version' => $device->clientVersion,
            'update_version' => $device->updateVersion,
        ]);
        return new Device(
            $this->connection->insertId(),
            $device->name,
            $device->publicKey,
            $device->defaultUserId,
            $device->createdAt,
            $device->enrolledAt,
            $device->lastSeenAt,
            $device->revokedAt,
            $device->clientVersion,
            $device->updateVersion
        );
    }

    public function findById(int $id): ?Device
    {
        $row = $this->connection->queryFirstRow('SELECT ' . self::COLUMNS . ' FROM devices WHERE id = %i', $id);
        return $row === null ? null : $this->hydrate($row);
    }

    public function findByPublicKey(string $publicKey): ?Device
    {
        $row = $this->connection->queryFirstRow(
            'SELECT ' . self::COLUMNS . ' FROM devices WHERE public_key = %s',
            $publicKey
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function all(): array
    {
        $rows = $this->connection->query('SELECT ' . self::COLUMNS . ' FROM devices ORDER BY id DESC');
        return array_map($this->hydrate(...), $rows);
    }

    public function enroll(int $id, string $publicKey, ?string $reportedName, int $now): void
    {
        $fields = ['public_key' => $publicKey, 'enrolled_at' => $now];
        $device = $this->findById($id);
        if ($device !== null && trim($device->name) === '' && $reportedName !== null && trim($reportedName) !== '') {
            $fields['name'] = $reportedName;
        }
        try {
            $this->connection->update('devices', $fields, 'id = %i', $id);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new DeviceKeyAlreadyEnrolledException('Public key is already enrolled.', 0, $exception);
            }
            throw $exception;
        }
    }

    public function touch(int $id, int $now, ?string $clientVersion = null): void
    {
        $fields = ['last_seen_at' => $now];
        if ($clientVersion !== null) {
            $fields['client_version'] = $clientVersion;
        }
        $this->connection->update('devices', $fields, 'id = %i', $id);
    }

    public function approveUpdate(int $id, string $version): void
    {
        $this->connection->update('devices', ['update_version' => $version], 'id = %i', $id);
    }

    public function clearDefaultUser(int $id): void
    {
        $this->connection->update('devices', ['default_user_id' => null], 'id = %i', $id);
    }

    public function revoke(int $id, int $now): void
    {
        $this->connection->update('devices', ['revoked_at' => $now], 'id = %i AND revoked_at IS NULL', $id);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Device
    {
        return new Device(
            (int) $row['id'],
            (string) $row['name'],
            $row['public_key'] === null ? null : (string) $row['public_key'],
            $row['default_user_id'] === null ? null : (string) $row['default_user_id'],
            (int) $row['created_at'],
            $row['enrolled_at'] === null ? null : (int) $row['enrolled_at'],
            $row['last_seen_at'] === null ? null : (int) $row['last_seen_at'],
            $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
            $row['client_version'] === null ? null : (string) $row['client_version'],
            $row['update_version'] === null ? null : (string) $row['update_version']
        );
    }
}
