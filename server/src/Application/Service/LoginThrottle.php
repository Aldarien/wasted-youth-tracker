<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\LoginAttemptRepositoryInterface;

/**
 * Locks a username+IP pair out of signing in after too many failures within a sliding window.
 * The lock lifts by itself once enough failures have aged out of the window.
 */
final class LoginThrottle
{
    public const DEFAULT_MAX_FAILURES = 5;
    public const DEFAULT_WINDOW_SECONDS = 900;

    public function __construct(
        private readonly LoginAttemptRepositoryInterface $attempts,
        private readonly Clock $clock,
        private readonly int $maxFailures = self::DEFAULT_MAX_FAILURES,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS
    ) {
    }

    public function isLocked(string $username, string $ip): bool
    {
        return $this->attempts->countFailuresSince(
            $this->key($username),
            $ip,
            $this->clock->now()->getTimestamp() - $this->windowSeconds
        ) >= $this->maxFailures;
    }

    public function recordFailure(string $username, string $ip): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->attempts->recordFailure($this->key($username), $ip, $now);
        $this->attempts->purgeBefore($now - $this->windowSeconds);
    }

    public function recordSuccess(string $username, string $ip): void
    {
        $this->attempts->clear($this->key($username), $ip);
    }

    /** Case-insensitive and length-bounded so variants of one name share a counter. */
    private function key(string $username): string
    {
        return mb_substr(mb_strtolower(trim($username)), 0, 64);
    }
}
