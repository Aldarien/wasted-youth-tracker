<?php

namespace Zieren\WYT\Application\Query;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface;

/** The history of one child, newest first, grouped by day in the app's time zone. */
class ActivityHistoryService
{
    public const DAYS = 90;
    public const PER_PAGE = 100;

    public function __construct(
        private readonly Clock $clock,
        private readonly ActivityHistoryRepositoryInterface $history
    ) {
    }

    /** "N min", or "less than 1 min", for a window of this many seconds. */
    public static function durationLabel(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        return $minutes < 1 ? 'less than 1 min' : $minutes . ' min';
    }

    /**
     * @return array{page: int, hasOlder: bool, days: array<string, list<array<string, mixed>>>}
     *     days is keyed by date (Y-m-d), newest first
     */
    public function page(string $userId, int $page): array
    {
        $page = max(1, min($page, 100000));
        $now = $this->clock->now();
        // Today and the 89 days before it.
        $from = $now->setTime(0, 0)->modify('-' . (self::DAYS - 1) . ' days');
        // One row more than shown tells whether there is an older page.
        $rows = $this->history->queryNewestPage(
            $userId,
            $from->getTimestamp(),
            $now->getTimestamp() + 1,
            self::PER_PAGE + 1,
            ($page - 1) * self::PER_PAGE
        );
        $days = [];
        foreach (array_slice($rows, 0, self::PER_PAGE) as $row) {
            $start = $now->setTimestamp($row['from']);
            $days[$start->format('Y-m-d')][] = [
                'from' => $row['from'],
                'to' => $row['to'],
                'time' => $start->format('H:i'),
                'duration' => self::durationLabel($row['to'] - $row['from']),
                'class' => $row['class'],
                'title' => $row['title'],
                'site' => $row['hostname'],
                'device' => $row['device'],
                'process' => $row['process'],
                'path' => $row['path'],
                'url' => $row['url'],
            ];
        }
        return ['page' => $page, 'hasOlder' => count($rows) > self::PER_PAGE, 'days' => $days];
    }
}
