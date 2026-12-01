<?php

namespace Zieren\WYT\Application\Query;

use DateTimeImmutable;
use Zieren\WYT\Application\ViewModel\TrendChartView;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface;

/** P4-3.1 to P4-3.3: daily time per child over a window, a trend chart model and a comparison. */
class ActivityTrendService
{
    public const DEFAULT_DAYS = 30;
    public const MAX_DAYS = 90;

    private const WIDTH = 720;
    private const HEIGHT = 280;
    private const LEFT = 48;
    private const RIGHT = 16;
    private const TOP = 12;
    private const BOTTOM = 32;
    /** Colour-blind friendly palette, cycled per child. */
    private const COLORS = ['#0072B2', '#D55E00', '#009E73', '#CC79A7', '#E69F00', '#56B4E9'];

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

    /** @param User[] $users */
    public function getChart(array $users, int $days = self::DEFAULT_DAYS): TrendChartView
    {
        $days = $this->clampDays($days);
        $perUser = [];
        foreach ($users as $user) {
            $perUser[$user->id] = $this->dailySeconds($user->id, $days);
        }
        $dates = $perUser ? array_keys(reset($perUser)) : $this->emptyDates($days);

        $maxSeconds = 0;
        foreach ($perUser as $perDay) {
            $maxSeconds = max($maxSeconds, ...array_values($perDay));
        }
        $maxHours = max(1, (int) ceil($maxSeconds / 3600));

        $plotW = self::WIDTH - self::LEFT - self::RIGHT;
        $plotH = self::HEIGHT - self::TOP - self::BOTTOM;
        $step = count($dates) > 1 ? $plotW / (count($dates) - 1) : 0;

        $series = [];
        $comparison = [];
        $i = 0;
        foreach ($perUser as $userId => $perDay) {
            $color = self::COLORS[$i++ % count(self::COLORS)];
            $points = [];
            $n = 0;
            foreach ($perDay as $seconds) {
                $x = self::LEFT + $n++ * $step;
                $y = self::TOP + $plotH - ($seconds / 3600) / $maxHours * $plotH;
                $points[] = round($x, 1) . ',' . round($y, 1);
            }
            $total = array_sum($perDay);
            $series[] = [
                'user' => (string) $userId,
                'color' => $color,
                'points' => implode(' ', $points),
                'totalSeconds' => $total,
                'secondsByDate' => $perDay,
            ];
            $comparison[] = [
                'user' => (string) $userId,
                'color' => $color,
                'totalSeconds' => $total,
                'last7Seconds' => array_sum(array_slice($perDay, -7)),
                'averageSeconds' => intdiv($total, max(1, count($perDay))),
                'width' => 0.0,
            ];
        }
        $maxAverage = max(array_merge([1], array_column($comparison, 'averageSeconds')));
        foreach ($comparison as &$row) {
            $row['width'] = round($row['averageSeconds'] / $maxAverage * 100, 1);
        }
        unset($row);

        $yTicks = [];
        for ($h = 0; $h <= $maxHours; $h++) {
            $yTicks[] = ['y' => round(self::TOP + $plotH - $h / $maxHours * $plotH, 1), 'label' => $h . 'h'];
        }
        $xTicks = [];
        $every = max(1, (int) ceil(count($dates) / 6));
        foreach ($dates as $n => $date) {
            if ($n % $every === 0 || $n === count($dates) - 1) {
                $xTicks[] = ['x' => round(self::LEFT + $n * $step, 1), 'label' => substr($date, 5)];
            }
        }

        return new TrendChartView(
            $days,
            $dates,
            $series,
            $yTicks,
            $xTicks,
            $comparison,
            self::WIDTH,
            self::HEIGHT,
            self::LEFT,
            self::WIDTH - self::RIGHT,
            self::TOP,
            self::HEIGHT - self::BOTTOM
        );
    }

    public function clampDays(int $days): int
    {
        return max(1, min(self::MAX_DAYS, $days));
    }

    /** @return list<string> */
    private function emptyDates(int $days): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $dates = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dates[] = $today->modify("-$i days")->format('Y-m-d');
        }
        return $dates;
    }
}
