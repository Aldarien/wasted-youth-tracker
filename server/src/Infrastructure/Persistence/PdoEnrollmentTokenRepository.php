<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Entity\EnrollmentToken;
use Zieren\WYT\Domain\Repository\EnrollmentTokenRepositoryInterface;

class PdoEnrollmentTokenRepository implements EnrollmentTokenRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function add(EnrollmentToken $token): void
    {
        $this->connection->insert('enrollment_tokens', [
            'token_hash' => $token->tokenHash,
            'device_id' => $token->deviceId,
            'created_at' => $token->createdAt,
            'expires_at' => $token->expiresAt,
            'used_at' => $token->usedAt,
        ]);
    }

    public function findByHash(string $tokenHash, bool $forUpdate = false): ?EnrollmentToken
    {
        $row = $this->connection->queryFirstRow(
            'SELECT token_hash, device_id, created_at, expires_at, used_at FROM enrollment_tokens '
            . 'WHERE token_hash = %s' . ($forUpdate ? ' FOR UPDATE' : ''),
            $tokenHash
        );
        if ($row === null) {
            return null;
        }
        return new EnrollmentToken(
            (string) $row['token_hash'],
            (int) $row['device_id'],
            (int) $row['created_at'],
            (int) $row['expires_at'],
            $row['used_at'] === null ? null : (int) $row['used_at']
        );
    }

    public function markUsed(string $tokenHash, int $now): void
    {
        $this->connection->update('enrollment_tokens', ['used_at' => $now], 'token_hash = %s AND used_at IS NULL', $tokenHash);
    }
}
