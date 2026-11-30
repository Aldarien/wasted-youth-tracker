<?php

namespace Zieren\WYT\Infrastructure\Security;

use Zieren\WYT\Domain\Security\PasswordHasherInterface;

/** Argon2id via password_hash(); the salt is generated and embedded in the hash. */
final class PasswordHasher implements PasswordHasherInterface
{
    /** @param array<string, int> $options memory_cost, time_cost, threads */
    public function __construct(private readonly array $options = [])
    {
    }

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, $this->options);
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options);
    }
}
