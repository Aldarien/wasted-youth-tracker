<?php

namespace Zieren\WYT\Application\ViewModel;

/**
 * Draws the trend chart (P4-3): turns the numbers of the parent API's trends() into SVG coordinates,
 * colours and tick labels, so the template only prints them. The geometry is a page matter and stays
 * out of the API. Pure: no clock, no database.
 */
final class TrendChartPresenter
{
    private const WIDTH = 720;
    private const HEIGHT = 280;
    private const LEFT = 48;
    private const RIGHT = 16;
    private const TOP = 12;
    private const BOTTOM = 32;
    /** Colour-blind friendly palette, cycled per child. */
    private const COLORS = ['#0072B2', '#D55E00', '#009E73', '#CC79A7', '#E69F00', '#56B4E9'];

    /**
     * @param array<string, mixed> $trends the answer of ParentApi::trends()
     */
    public function present(array $trends): TrendChartView
    {
        $children = $trends['children'];
        $dates = $children ? array_column($children[0]['per_day'], 'date') : [];

        $maxSeconds = 0;
        foreach ($children as $child) {
            $maxSeconds = max($maxSeconds, 0, ...array_column($child['per_day'], 'seconds'));
        }
        $maxHours = max(1, (int) ceil($maxSeconds / 3600));

        $plotW = self::WIDTH - self::LEFT - self::RIGHT;
        $plotH = self::HEIGHT - self::TOP - self::BOTTOM;
        $step = count($dates) > 1 ? $plotW / (count($dates) - 1) : 0;

        $series = [];
        $comparison = [];
        foreach ($children as $i => $child) {
            $color = self::COLORS[$i % count(self::COLORS)];
            $points = [];
            foreach ($child['per_day'] as $n => $day) {
                $x = self::LEFT + $n * $step;
                $y = self::TOP + $plotH - ($day['seconds'] / 3600) / $maxHours * $plotH;
                $points[] = round($x, 1) . ',' . round($y, 1);
            }
            $series[] = [
                'user' => (string) $child['id'],
                'color' => $color,
                'points' => implode(' ', $points),
                'totalSeconds' => $child['total_seconds'],
            ];
            $comparison[] = [
                'user' => (string) $child['id'],
                'color' => $color,
                'totalSeconds' => $child['total_seconds'],
                'last7Seconds' => $child['last_7_seconds'],
                'averageSeconds' => $child['average_seconds'],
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
            $trends['days'],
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
}
