<?php

namespace Zieren\WYT\Application\Report;

use DateTimeImmutable;

final class WeeklyReport
{
    /** @param list<ChildReport> $children */
    public function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly array $children
    ) {
    }
}
