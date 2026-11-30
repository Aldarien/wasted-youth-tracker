<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Domain\Exception\ParentAlreadyExistsException;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;

final class InMemoryParentRepository implements ParentRepositoryInterface
{
    /** @var array<int, ParentUser> */
    private array $parents = [];
    private int $nextId = 1;

    public function add(ParentUser $parent): ParentUser
    {
        if ($this->findByUsername($parent->username) !== null) {
            throw new ParentAlreadyExistsException('Parent username already exists.');
        }
        $saved = new ParentUser($this->nextId++, $parent->username, $parent->passwordHash, $parent->createdAt);
        $this->parents[$saved->id] = $saved;
        return $saved;
    }

    public function findById(int $id): ?ParentUser
    {
        return $this->parents[$id] ?? null;
    }

    public function findByUsername(string $username): ?ParentUser
    {
        foreach ($this->parents as $parent) {
            if (strcasecmp($parent->username, $username) === 0) {
                return $parent;
            }
        }
        return null;
    }

    public function count(): int
    {
        return count($this->parents);
    }

    public function updatePasswordHash(int $id, string $passwordHash): void
    {
        $this->parents[$id] = $this->parents[$id]->withPasswordHash($passwordHash);
    }
}
