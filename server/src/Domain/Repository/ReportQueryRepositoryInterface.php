<?php

namespace Zieren\WYT\Domain\Repository;

use DateTimeImmutable;

interface ReportQueryRepositoryInterface
{
    /**
     * Activity windows of one child overlapping [from, to), clipped to it.
     *
     * @return list<array{from: int, to: int, classId: int, className: string, hostname: ?string}>
     */
    public function intervals(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
