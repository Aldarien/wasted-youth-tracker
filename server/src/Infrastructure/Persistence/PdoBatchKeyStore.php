<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use PDOException;
use Zieren\WYT\Domain\Repository\BatchKeyStoreInterface;

class PdoBatchKeyStore implements BatchKeyStoreInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function claim(int $deviceId, string $key, int $expiresAt, int $now): bool
    {
        $this->connection->delete('rx_batches', 'expires_at < %i', $now);
        try {
            $this->connection->insert('rx_batches', [
                'device_id' => $deviceId,
                'idempotency_key' => $key,
                'expires_at' => $expiresAt,
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw $exception;
        }
        return true;
    }
}
