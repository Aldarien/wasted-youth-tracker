<?php

namespace Zieren\WYT\Application\Service\Contract;

interface UserManagementServiceInterface
{
    public function addUser(string $id): int;

    public function removeUser(string $id): void;

    public function ackError(string $id, string $error): void;

    /** @throws \InvalidArgumentException when the new name is empty, too long, in use, or the child is unknown */
    public function renameUser(string $id, string $newId): void;

    /** Hides the child's current client error (the one getUnackedError reports). */
    public function dismissError(string $id): void;

    /**
     * @return \Zieren\WYT\Domain\Entity\User[]
     */
    public function getUsers(): array;

    public function getUnackedError(string $id): string;
}
