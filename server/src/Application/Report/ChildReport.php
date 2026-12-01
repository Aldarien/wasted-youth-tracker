<?php

namespace Zieren\WYT\Application\Report;

final class ChildReport
{
    /**
     * @param int $activeSeconds time with any window in the foreground (overlaps counted once)
     * @param list<array{name: string, seconds: int}> $byClass descending by time
     * @param list<array{site: string, seconds: int}> $topSites descending by time
     */
    public function __construct(
        public readonly string $userId,
        public readonly int $activeSeconds,
        public readonly array $byClass,
        public readonly array $topSites
    ) {
    }
}
