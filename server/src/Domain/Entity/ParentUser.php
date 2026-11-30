<?php

namespace Zieren\WYT\Domain\Entity;

/**
 * A parent account that may sign in to the admin UI. Named ParentUser because
 * "Parent" is a reserved class name in PHP.
 */
final class ParentUser
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $username,
        public readonly string $passwordHash,
        public readonly int $createdAt
    ) {
    }

    public function withPasswordHash(string $passwordHash): self
    {
        return new self($this->id, $this->username, $passwordHash, $this->createdAt);
    }
}
