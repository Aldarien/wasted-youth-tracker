<?php

namespace Zieren\WYT\Domain\Repository;

/** Log of failed sign-in attempts, keyed by username and client address. Times are unix seconds. */
interface LoginAttemptRepositoryInterface
{
    public function recordFailure(string $username, string $ip, int $at): void;

    public function countFailuresSince(string $username, string $ip, int $since): int;

    /** Forgets the failures of one username+IP, e.g. after a successful sign-in. */
    public function clear(string $username, string $ip): void;

    /** Drops every failure older than $before (housekeeping). */
    public function purgeBefore(int $before): void;
}
