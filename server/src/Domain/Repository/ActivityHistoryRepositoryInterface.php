<?php

namespace Zieren\WYT\Domain\Repository;

/** Read side for charts and exports (P4-3). */
interface ActivityHistoryRepositoryInterface
{
    /**
     * Intervals [from_ts, to_ts] with a non-empty title that overlap the window, unclipped.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function queryIntervals(string $userId, int $fromTs, int $toTs): array;

    /**
     * One keyset page of activity rows ordered by (from_ts, title), starting after the cursor.
     *
     * @return list<array{from: int, to: int, class: string, title: string, hostname: ?string}>
     */
    public function queryHistoryPage(
        string $userId,
        int $fromTs,
        int $toTs,
        int $afterFromTs,
        string $afterTitle,
        int $limit
    ): array;

    /**
     * Rows overlapping the window with a non-empty title, newest first, with the PC's name.
     *
     * @return list<array{from: int, to: int, class: string, title: string, hostname: ?string, device: ?string, process: ?string, path: ?string, url: ?string}>
     */
    public function queryNewestPage(string $userId, int $fromTs, int $toTs, int $limit, int $offset): array;
}
