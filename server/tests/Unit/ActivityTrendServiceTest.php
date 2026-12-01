<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\FakeActivityHistoryRepository;

final class ActivityTrendServiceTest extends TestCase
{
    private FakeActivityHistoryRepository $history;
    private ActivityTrendService $service;

    protected function setUp(): void
    {
        $this->history = new FakeActivityHistoryRepository();
        $this->service = new ActivityTrendService(
            new FrozenClock(new DateTimeImmutable('2026-03-10 12:00:00')),
            $this->history
        );
    }

    private function ts(string $when): int
    {
        return (new DateTimeImmutable($when))->getTimestamp();
    }

    public function testDailySecondsCoversTheWholeWindowZeroFilled(): void
    {
        $days = $this->service->dailySeconds('kid', 30);

        $this->assertCount(30, $days);
        $this->assertSame('2026-02-09', array_key_first($days));
        $this->assertSame('2026-03-10', array_key_last($days));
        $this->assertSame(0, array_sum($days));
    }

    public function testIntervalsAreSummedPerDay(): void
    {
        $this->history->add('kid', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 10:30'));
        $this->history->add('kid', $this->ts('2026-03-10 11:00'), $this->ts('2026-03-10 11:15'), 'other');
        $this->history->add('kid', $this->ts('2026-03-09 08:00'), $this->ts('2026-03-09 09:00'));

        $days = $this->service->dailySeconds('kid', 7);

        $this->assertSame(2700, $days['2026-03-10']);
        $this->assertSame(3600, $days['2026-03-09']);
    }

    public function testIntervalCrossingMidnightIsSplit(): void
    {
        $this->history->add('kid', $this->ts('2026-03-09 23:30'), $this->ts('2026-03-10 00:45'));

        $days = $this->service->dailySeconds('kid', 7);

        $this->assertSame(1800, $days['2026-03-09']);
        $this->assertSame(2700, $days['2026-03-10']);
    }

    public function testActivityOutsideTheWindowIsIgnoredAndOtherChildrenDoNotLeak(): void
    {
        $this->history->add('kid', $this->ts('2026-01-01 10:00'), $this->ts('2026-01-01 11:00'));
        $this->history->add('sis', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 11:00'));

        $this->assertSame(0, array_sum($this->service->dailySeconds('kid', 30)));
    }

    public function testWindowIsClamped(): void
    {
        $this->assertSame(1, $this->service->clampDays(0));
        $this->assertSame(ActivityTrendService::MAX_DAYS, $this->service->clampDays(5000));
        $this->assertCount(ActivityTrendService::MAX_DAYS, $this->service->dailySeconds('kid', 5000));
    }

    public function testChartHasOneSeriesPerChildAndComparisonRows(): void
    {
        $this->history->add('kid', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 12:00'));
        $this->history->add('sis', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 11:00'));

        $chart = $this->service->getChart([new User('kid'), new User('sis')], 30);

        $this->assertCount(2, $chart->series);
        $this->assertCount(30, $chart->dates);
        $this->assertSame(30, count(explode(' ', $chart->series[0]['points'])));
        $this->assertNotSame($chart->series[0]['color'], $chart->series[1]['color']);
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
        $this->history->add('kid', $this->ts('2026-03-10 09:00'), $this->ts('2026-03-10 11:00'));

        $chart = $this->service->getChart([new User('kid')], 3);
        $points = explode(' ', $chart->series[0]['points']);

        $this->assertSame($chart->plotRight . ',' . $chart->plotTop, end($points));
    }

    public function testChartWithoutChildrenStillHasAxis(): void
    {
        $chart = $this->service->getChart([], 30);

        $this->assertSame([], $chart->series);
        $this->assertCount(30, $chart->dates);
        $this->assertNotEmpty($chart->xTicks);
    }
}
