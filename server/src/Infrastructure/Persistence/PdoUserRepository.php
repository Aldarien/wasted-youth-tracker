<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

class PdoUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function save(User $user): void
    {
        $this->connection->insert('users', ['id' => $user->id]);
    }

    public function delete(string $id): void
    {
        $this->connection->delete('users', 'id = %s', $id);
    }

    public function findAll(): array
    {
        $rows = $this->connection->query('SELECT id, total_limit_id, last_error, acked_error FROM users ORDER BY id');
        return array_map(fn ($row) => new User(
            $row['id'],
            $row['total_limit_id'] ? (int) $row['total_limit_id'] : null,
            $row['last_error'] ?? '',
            $row['acked_error'] ?? ''
        ), $rows);
    }

    public function findById(string $id): ?User
    {
        $row = $this->connection->queryFirstRow(
            'SELECT id, total_limit_id, last_error, acked_error FROM users WHERE id = %s',
            $id
        );
        if (!$row) {
            return null;
        }
        return new User(
            $row['id'],
            $row['total_limit_id'] ? (int) $row['total_limit_id'] : null,
            $row['last_error'] ?? '',
            $row['acked_error'] ?? ''
        );
    }

    public function updateTotalLimit(string $id, int $limitId): void
    {
        $this->connection->update('users', ['total_limit_id' => $limitId], 'id = %s', $id);
    }

    public function updateLastError(string $id, string $error): void
    {
        $this->connection->update('users', ['last_error' => $error], 'id = %s', $id);
    }

    public function updateAckedError(string $id, string $ackedError): void
    {
        $this->connection->update('users', ['acked_error' => $ackedError], 'id = %s', $id);
    }

    /**
     * The foreign keys do not cascade on update, so the new user row comes first, then every row that
     * points at the old one is moved, then the old row goes (nothing references it any more).
     */
    public function rename(string $id, string $newId): void
    {
        $row = $this->connection->queryFirstRow(
            'SELECT total_limit_id, last_error, acked_error FROM users WHERE id = %s',
            $id
        );
        if ($row === null) {
            throw new \InvalidArgumentException("Unknown child: $id");
        }
        $this->connection->insert('users', [
            'id' => $newId,
            'total_limit_id' => $row['total_limit_id'],
            'last_error' => $row['last_error'] ?? '',
            'acked_error' => $row['acked_error'] ?? '',
        ]);
        foreach ([['activity', 'user'], ['limits', 'user'], ['user_config', 'user'], ['overrides', 'user'],
                  ['devices', 'default_user_id'], ['device_accounts', 'user_id']] as [$table, $column]) {
            $this->connection->update($table, [$column => $newId], "$column = %s", $id);
        }
        $this->connection->delete('users', 'id = %s', $id);
    }

}
