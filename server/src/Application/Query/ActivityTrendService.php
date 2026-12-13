<?php

namespace Zieren\WYT\Application\Query;

use DateTimeImmutable;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface;

/** P4-3.1 to P4-3.3: daily time per child over a window and the totals of a comparison. */
class ActivityTrendService
{
    public const DEFAULT_DAYS = 30;
    public const MAX_DAYS = 90;

    public function __construct(
        private readonly Clock $clock,
        private readonly ActivityHistoryRepositoryInterface $history
    ) {
    }

    /**
     * Seconds of activity per calendar day (server time zone), oldest first, zero-filled.
     * Intervals that cross midnight are split between the days.
     *
     * @return array<string, int> date (Y-m-d) => seconds
     */
    public function dailySeconds(string $userId, int $days = self::DEFAULT_DAYS): array
    {
        $days = $this->clampDays($days);
        $today = $this->clock->now()->setTime(0, 0);
        $first = $today->modify('-' . ($days - 1) . ' days');
        $end = $today->modify('+1 day');

        $perDay = [];
        for ($d = $first; $d < $end; $d = $d->modify('+1 day')) {
            $perDay[$d->format('Y-m-d')] = 0;
        }
        foreach ($this->history->queryIntervals($userId, $first->getTimestamp(), $end->getTimestamp()) as [$from, $to]) {
            $cursor = max($from, $first->getTimestamp());
            $stop = min($to, $end->getTimestamp());
            while ($cursor < $stop) {
                $day = (new DateTimeImmutable('@' . $cursor))->setTimezone($today->getTimezone());
                $dayEnd = $day->setTime(0, 0)->modify('+1 day')->getTimestamp();
                $slice = min($stop, $dayEnd) - $cursor;
                $perDay[$day->format('Y-m-d')] += $slice;
                $cursor += $slice;
            }
        }
        return $perDay;
    }

    /**
     * Daily seconds per child, with the totals the comparison needs. Numbers only: drawing them is the page's job.
     *
     * @param User[] $users
     * @return array{days: int, children: list<array{user: string, secondsByDate: array<string, int>, totalSeconds: int, last7Seconds: int, averageSeconds: int}>}
     */
    public function trends(array $users, int $days = self::DEFAULT_DAYS): array
    {
        $days = $this->clampDays($days);
        $children = [];
        foreach ($users as $user) {
            $perDay = $this->dailySeconds($user->id, $days);
            $total = array_sum($perDay);
            $children[] = [
                'user' => (string) $user->id,
                'secondsByDate' => $perDay,
                'totalSeconds' => $total,
                'last7Seconds' => array_sum(array_slice($perDay, -7)),
                'averageSeconds' => intdiv($total, max(1, count($perDay))),
            ];
        }
        return ['days' => $days, 'children' => $children];
    }

    public function clampDays(int $days): int
    {
        return max(1, min(self::MAX_DAYS, $days));
    }
}
