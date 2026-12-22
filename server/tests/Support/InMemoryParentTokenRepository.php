<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Repository\ParentTokenRepositoryInterface;

final class InMemoryParentTokenRepository implements ParentTokenRepositoryInterface
{
    /** @var array<int, ParentToken> keyed by id, in insertion order */
    private array $tokens = [];

    public function add(ParentToken $token): ParentToken
    {
        $id = count($this->tokens) + 1;
        return $this->tokens[$id] = $this->copy($token, $id, $token->lastUsedAt, $token->revokedAt);
    }

    public function findByHash(string $hash): ?ParentToken
    {
        foreach ($this->tokens as $token) {
            if ($token->tokenHash === $hash) {
                return $token;
            }
        }
        return null;
    }

    public function all(): array
    {
        return array_reverse(array_values($this->tokens));
    }

    public function revoke(int $id, int $at): void
    {
        $t = $this->tokens[$id] ?? null;
        if ($t !== null && $t->revokedAt === null) {
            $this->tokens[$id] = $this->copy($t, $id, $t->lastUsedAt, $at);
        }
    }

    public function touch(int $id, int $at): void
    {
        $t = $this->tokens[$id] ?? null;
        if ($t !== null) {
            $this->tokens[$id] = $this->copy($t, $id, $at, $t->revokedAt);
        }
    }

    private function copy(ParentToken $t, int $id, ?int $lastUsedAt, ?int $revokedAt): ParentToken
    {
        return new ParentToken(
            $id,
            $t->parentId,
            $t->name,
            $t->level,
            $t->tokenHash,
            $t->createdAt,
            $t->expiresAt,
            $lastUsedAt,
            $revokedAt,
            $t->parentName
        );
    }
}
