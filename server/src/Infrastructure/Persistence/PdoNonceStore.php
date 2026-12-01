<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use PDOException;
use Zieren\WYT\Domain\Repository\NonceStoreInterface;

class PdoNonceStore implements NonceStoreInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function remember(int $deviceId, string $nonce, int $expiresAt, int $now): bool
    {
        $this->connection->delete('request_nonces', 'expires_at < %i', $now);
        try {
            $this->connection->insert('request_nonces', [
                'device_id' => $deviceId,
                'nonce' => $nonce,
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
