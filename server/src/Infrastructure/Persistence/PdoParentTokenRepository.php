<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Repository\ParentTokenRepositoryInterface;
use Zieren\WYT\Domain\Security\TokenLevel;

class PdoParentTokenRepository implements ParentTokenRepositoryInterface
{
    private const SELECT = 'SELECT t.id, t.parent_id, t.name, t.level, t.token_hash, t.created_at, '
        . 't.expires_at, t.last_used_at, t.revoked_at, p.username AS parent_name '
        . 'FROM parent_tokens t JOIN parents p ON p.id = t.parent_id';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function add(ParentToken $token): ParentToken
    {
        $this->connection->insert('parent_tokens', [
            'parent_id' => $token->parentId,
            'name' => $token->name,
            'level' => $token->level->value,
            'token_hash' => $token->tokenHash,
            'created_at' => $token->createdAt,
            'expires_at' => $token->expiresAt,
            'last_used_at' => $token->lastUsedAt,
            'revoked_at' => $token->revokedAt,
        ]);
        return new ParentToken(
            $this->connection->insertId(),
            $token->parentId,
            $token->name,
            $token->level,
            $token->tokenHash,
            $token->createdAt,
            $token->expiresAt,
            $token->lastUsedAt,
            $token->revokedAt,
            $token->parentName
        );
    }

    public function findByHash(string $hash): ?ParentToken
    {
        $row = $this->connection->queryFirstRow(self::SELECT . ' WHERE t.token_hash = %s', $hash);
        return $row === null ? null : $this->hydrate($row);
    }

    public function all(): array
    {
        return array_map(
            $this->hydrate(...),
            $this->connection->query(self::SELECT . ' ORDER BY t.created_at DESC, t.id DESC')
        );
    }

    public function revoke(int $id, int $at): void
    {
        $this->connection->update('parent_tokens', ['revoked_at' => $at], 'id = %i AND revoked_at IS NULL', $id);
    }

    public function touch(int $id, int $at): void
    {
        $this->connection->update('parent_tokens', ['last_used_at' => $at], 'id = %i', $id);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ParentToken
    {
        return new ParentToken(
            (int) $row['id'],
            (int) $row['parent_id'],
            (string) $row['name'],
            TokenLevel::from((string) $row['level']),
            (string) $row['token_hash'],
            (int) $row['created_at'],
            (int) $row['expires_at'],
            $row['last_used_at'] === null ? null : (int) $row['last_used_at'],
            $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
            (string) $row['parent_name']
        );
    }
}
