<?php

namespace Zieren\WYT\Domain\Repository;

use DateTimeImmutable;

interface ActivityQueryRepositoryInterface
{
    /**
     * @return array<int, array<string, int>>
     */
    public function queryTimeSpentByLimitAndDate(string $userId, DateTimeImmutable $from, ?DateTimeImmutable $to): array;

    /**
     * @return array<int, array{0: string, 1: int, 2: string, 3: string}>
     */
    public function queryTimeSpentByTitle(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Rows of [from timestamp, to timestamp, class name, title, hostname, PC name, program file
     * name, program path, page address], newest first. Everything after the title may be null.
     *
     * @return array<int, array{0: int, 1: int, 2: string, 3: string, 4: ?string, 5?: ?string, 6?: ?string, 7?: ?string, 8?: ?string}>
     */
    public function queryTitleSequence(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Rows of [seconds, title, last seen as local time text, last seen as Unix seconds].
     *
     * @return array<int, array{0: int, 1: string, 2: string, 3: int}>
     */
    public function queryTopUnclassified(
        string $userId,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $orderBySum,
        int $num
    ): array;
}
