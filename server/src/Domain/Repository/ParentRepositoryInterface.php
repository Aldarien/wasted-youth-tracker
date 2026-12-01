<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\ParentUser;

interface ParentRepositoryInterface
{
    /**
     * Inserts a new parent and returns it with its id.
     *
     * @throws \Zieren\WYT\Domain\Exception\ParentAlreadyExistsException when the username is taken
     */
    public function add(ParentUser $parent): ParentUser;

    public function findById(int $id): ?ParentUser;

    /** Usernames are matched case-insensitively. */
    public function findByUsername(string $username): ?ParentUser;

    public function count(): int;

    public function updatePasswordHash(int $id, string $passwordHash): void;
}
