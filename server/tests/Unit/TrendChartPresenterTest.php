<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\TrendChartPresenter;

/** The drawing of the trend chart, from the numbers of the parent API's trends(). Pure: no clock, no database. */
final class TrendChartPresenterTest extends TestCase
{
    /**
     * @param array<string, int> $secondsByDate
     * @return array<string, mixed>
     */
    private static function child(string $id, array $secondsByDate): array
    {
        $total = array_sum($secondsByDate);
        return [
            'id' => $id,
            'total_seconds' => $total,
            'last_7_seconds' => array_sum(array_slice($secondsByDate, -7)),
            'average_seconds' => intdiv($total, max(1, count($secondsByDate))),
            'per_day' => array_map(
                static fn (string $date, int $seconds): array => ['date' => $date, 'seconds' => $seconds],
                array_keys($secondsByDate),
                array_values($secondsByDate)
            ),
        ];
    }

    /** The last day ends on 2026-03-10; only that day has time. @return array<string, int> */
    private static function days(int $count, int $lastSeconds): array
    {
        $days = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $days[date('Y-m-d', strtotime("2026-03-10 -$i days"))] = $i === 0 ? $lastSeconds : 0;
        }
        return $days;
    }

    public function testChartHasOneSeriesPerChildAndComparisonRows(): void
    {
        $chart = (new TrendChartPresenter())->present([
            'days' => 30,
            'children' => [self::child('kid', self::days(30, 7200)), self::child('sis', self::days(30, 3600))],
        ]);

        $this->assertSame(30, $chart->days);
        $this->assertCount(2, $chart->series);
        $this->assertCount(30, $chart->dates);
        $this->assertSame('2026-02-09', $chart->dates[0]);
        $this->assertSame(30, count(explode(' ', $chart->series[0]['points'])));
        $this->assertSame('kid', $chart->series[0]['user']);
        $this->assertNotSame($chart->series[0]['color'], $chart->series[1]['color']);
        $this->assertSame($chart->series[0]['color'], $chart->comparison[0]['color']);
        $this->assertSame(7200, $chart->series[0]['totalSeconds']);
        $this->assertSame(7200, $chart->comparison[0]['last7Seconds']);
        $this->assertSame(240, $chart->comparison[0]['averageSeconds']);
        $this->assertSame(100.0, $chart->comparison[0]['width']);
        $this->assertSame(50.0, $chart->comparison[1]['width']);
        $this->assertSame('0h', $chart->yTicks[0]['label']);
        $this->assertSame('2h', $chart->yTicks[count($chart->yTicks) - 1]['label']);
    }

    public function testBusiestDayTouchesTheTopOfThePlot(): void
    {
        $chart = (new TrendChartPresenter())->present(['days' => 3, 'children' => [self::child('kid', self::days(3, 7200))]]);
        $points = explode(' ', $chart->series[0]['points']);

        $this->assertSame($chart->plotRight . ',' . $chart->plotTop, end($points));
    }

    public function testQuietestDayTouchesTheBottomOfThePlot(): void
    {
        $chart = (new TrendChartPresenter())->present(['days' => 3, 'children' => [self::child('kid', self::days(3, 7200))]]);

        $this->assertStringStartsWith($chart->plotLeft . ',' . $chart->plotBottom . ' ', $chart->series[0]['points']);
    }

    public function testAxisLabelsAreEveryNthDayAndTheLast(): void
    {
        $chart = (new TrendChartPresenter())->present(['days' => 30, 'children' => [self::child('kid', self::days(30, 60))]]);

        $labels = array_column($chart->xTicks, 'label');
        $this->assertSame('02-09', $labels[0]);
        $this->assertSame('03-10', $labels[count($labels) - 1]);
        $this->assertSame(['0h', '1h'], array_column($chart->yTicks, 'label'));
    }

    public function testThePlotHasTheFixedFrame(): void
    {
        $chart = (new TrendChartPresenter())->present(['days' => 1, 'children' => [self::child('kid', self::days(1, 0))]]);

        $this->assertSame([720, 280, 48, 704, 12, 248], [
            $chart->width, $chart->height, $chart->plotLeft, $chart->plotRight, $chart->plotTop, $chart->plotBottom,
        ]);
        $this->assertSame('48,248', $chart->series[0]['points']);
    }

    public function testColoursCycleAfterTheSixthChild(): void
    {
        $children = [];
        foreach (range(1, 7) as $i) {
            $children[] = self::child("c$i", self::days(2, 60));
        }

        $chart = (new TrendChartPresenter())->present(['days' => 2, 'children' => $children]);

        $this->assertSame($chart->series[0]['color'], $chart->series[6]['color']);
        $this->assertNotSame($chart->series[0]['color'], $chart->series[5]['color']);
    }

    public function testWithoutChildrenThereIsNothingToDraw(): void
    {
        $chart = (new TrendChartPresenter())->present(['days' => 30, 'children' => []]);

        $this->assertSame(30, $chart->days);
        $this->assertSame([], $chart->series);
        $this->assertSame([], $chart->comparison);
    }
}
