<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\SessionPruningInterface;

/**
 * PHP session storage in the `sessions` table, so that any replica can serve any request.
 * Expired rows are never returned; they are removed by gc() and by `bin/prune.php`.
 */
final class DatabaseSessionHandler implements
    SessionHandlerInterface,
    SessionUpdateTimestampHandlerInterface,
    SessionPruningInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Clock $clock,
        private readonly int $lifetimeSeconds
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $row = $this->connection->queryFirstRow(
            'SELECT data FROM sessions WHERE id = %s AND expires_at > %i',
            $id,
            $this->now()
        );
        return $row === null ? '' : (string) $row['data'];
    }

    public function write(string $id, string $data): bool
    {
        $this->connection->insertUpdate('sessions', [
            'id' => $id,
            'data' => $data,
            'expires_at' => $this->now() + $this->lifetimeSeconds,
        ]);
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->connection->delete('sessions', 'id = %s', $id);
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return $this->deleteExpired();
    }

    /** Used with session.use_strict_mode: an unknown or expired id is replaced by a new one. */
    public function validateId(string $id): bool
    {
        return $this->connection->queryFirstRow(
            'SELECT 1 AS present FROM sessions WHERE id = %s AND expires_at > %i',
            $id,
            $this->now()
        ) !== null;
    }

    /** Called instead of write() when the session data did not change: only slide the expiry. */
    public function updateTimestamp(string $id, string $data): bool
    {
        $this->connection->update(
            'sessions',
            ['expires_at' => $this->now() + $this->lifetimeSeconds],
            'id = %s',
            $id
        );
        return true;
    }

    public function deleteExpired(): int
    {
        $now = $this->now();
        $row = $this->connection->queryFirstRow('SELECT COUNT(*) AS expired FROM sessions WHERE expires_at <= %i', $now);
        $this->connection->delete('sessions', 'expires_at <= %i', $now);
        return (int) ($row['expired'] ?? 0);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
