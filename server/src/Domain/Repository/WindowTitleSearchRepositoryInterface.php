<?php

namespace Zieren\WYT\Domain\Repository;

use DateTimeImmutable;

/** Which of the window titles seen lately does a pattern catch. */
interface WindowTitleSearchRepositoryInterface
{
    /**
     * Distinct titles of all children since $from; `titles` holds at most $limit of the caught ones,
     * the latest first.
     *
     * @return array{matched: int, total: int, titles: list<string>}
     * @throws \InvalidArgumentException when the pattern is not valid
     */
    public function searchTitles(string $regex, DateTimeImmutable $from, int $limit): array;
}
