<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Repository\LoginAttemptRepositoryInterface;

final class InMemoryLoginAttempts implements LoginAttemptRepositoryInterface
{
    /** @var list<array{string, string, int}> */
    public array $rows = [];

    public function recordFailure(string $username, string $ip, int $at): void
    {
        $this->rows[] = [$username, $ip, $at];
    }

    public function countFailuresSince(string $username, string $ip, int $since): int
    {
        return count(array_filter(
            $this->rows,
            static fn (array $r): bool => $r[0] === $username && $r[1] === $ip && $r[2] > $since
        ));
    }

    public function clear(string $username, string $ip): void
    {
        $this->rows = array_values(array_filter(
            $this->rows,
            static fn (array $r): bool => !($r[0] === $username && $r[1] === $ip)
        ));
    }

    public function purgeBefore(int $before): void
    {
        $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r[2] > $before));
    }
}
