<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Repository\LoginAttemptRepositoryInterface;

class PdoLoginAttemptRepository implements LoginAttemptRepositoryInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function recordFailure(string $username, string $ip, int $at): void
    {
        $this->connection->insert('login_attempts', [
            'username' => $username,
            'ip' => $ip,
            'attempted_at' => $at,
        ]);
    }

    public function countFailuresSince(string $username, string $ip, int $since): int
    {
        $row = $this->connection->queryFirstRow(
            'SELECT COUNT(*) AS failures FROM login_attempts WHERE username = %s AND ip = %s AND attempted_at > %i',
            $username,
            $ip,
            $since
        );
        return (int) ($row['failures'] ?? 0);
    }

    public function clear(string $username, string $ip): void
    {
        $this->connection->delete('login_attempts', 'username = %s AND ip = %s', $username, $ip);
    }

    public function purgeBefore(int $before): void
    {
        $this->connection->delete('login_attempts', 'attempted_at <= %i', $before);
    }
}
