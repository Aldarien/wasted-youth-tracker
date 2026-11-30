<?php

namespace Zieren\WYT\Application\Service;

use DateTimeImmutable;

final class RetentionStatus
{
    public function __construct(
        public readonly ?int $days,
        public readonly ?DateTimeImmutable $nextCutoff,
        public readonly ?DateTimeImmutable $lastRunAt,
        public readonly ?DateTimeImmutable $lastCutoff
    ) {
    }
}
