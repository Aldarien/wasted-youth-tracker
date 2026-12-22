<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\ParentToken;

interface ParentTokenRepositoryInterface
{
    /** Inserts a new token and returns it with its id. */
    public function add(ParentToken $token): ParentToken;

    public function findByHash(string $hash): ?ParentToken;

    /** @return list<ParentToken> newest first */
    public function all(): array;

    /** The first revocation time stays; unknown ids are ignored. */
    public function revoke(int $id, int $at): void;

    /** Records when the token was last used. */
    public function touch(int $id, int $at): void;
}
