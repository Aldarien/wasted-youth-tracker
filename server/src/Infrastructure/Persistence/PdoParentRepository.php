<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use PDOException;
use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Domain\Exception\ParentAlreadyExistsException;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;

class PdoParentRepository implements ParentRepositoryInterface
{
    private const COLUMNS = 'id, username, password_hash, created_at';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function add(ParentUser $parent): ParentUser
    {
        try {
            $this->connection->insert('parents', [
                'username' => $parent->username,
                'password_hash' => $parent->passwordHash,
                'created_at' => $parent->createdAt,
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new ParentAlreadyExistsException('Parent username already exists.', 0, $exception);
            }
            throw $exception;
        }
        return new ParentUser(
            $this->connection->insertId(),
            $parent->username,
            $parent->passwordHash,
            $parent->createdAt
        );
    }

    public function findById(int $id): ?ParentUser
    {
        $row = $this->connection->queryFirstRow(
            'SELECT ' . self::COLUMNS . ' FROM parents WHERE id = %i',
            $id
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function findByUsername(string $username): ?ParentUser
    {
        $row = $this->connection->queryFirstRow(
            'SELECT ' . self::COLUMNS . ' FROM parents WHERE username = %s',
            $username
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function count(): int
    {
        $row = $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM parents');
        return (int) ($row['c'] ?? 0);
    }

    public function updatePasswordHash(int $id, string $passwordHash): void
    {
        $this->connection->update('parents', ['password_hash' => $passwordHash], 'id = %i', $id);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ParentUser
    {
        return new ParentUser(
            (int) $row['id'],
            (string) $row['username'],
            (string) $row['password_hash'],
            (int) $row['created_at']
        );
    }
}
