<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Entity\UninstallCode;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;

class PdoUninstallCodeRepository implements UninstallCodeRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function save(UninstallCode $code): void
    {
        $this->connection->replace('uninstall_codes', [[
            'device_id' => $code->deviceId,
            'code_hash' => $code->codeHash,
            'created_at' => $code->createdAt,
            'expires_at' => $code->expiresAt,
            'failed_attempts' => $code->failedAttempts,
            'used_at' => $code->usedAt,
        ]]);
    }

    public function find(int $deviceId, bool $forUpdate = false): ?UninstallCode
    {
        $row = $this->connection->queryFirstRow(
            'SELECT device_id, code_hash, created_at, expires_at, failed_attempts, used_at FROM uninstall_codes '
            . 'WHERE device_id = %i' . ($forUpdate ? ' FOR UPDATE' : ''),
            $deviceId
        );
        if ($row === null) {
            return null;
        }
        return new UninstallCode(
            (int) $row['device_id'],
            (string) $row['code_hash'],
            (int) $row['created_at'],
            (int) $row['expires_at'],
            (int) $row['failed_attempts'],
            $row['used_at'] === null ? null : (int) $row['used_at']
        );
    }

    public function recordFailure(int $deviceId): void
    {
        $this->connection->rawQuery(
            'UPDATE uninstall_codes SET failed_attempts = failed_attempts + 1 WHERE device_id = %i',
            $deviceId
        );
    }

    public function markUsed(int $deviceId, int $now): void
    {
        $this->connection->update('uninstall_codes', ['used_at' => $now], 'device_id = %i AND used_at IS NULL', $deviceId);
    }
}
