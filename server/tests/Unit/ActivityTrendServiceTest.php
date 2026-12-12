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

    public function testTrendsHaveOneRowPerChildWithTotalLastWeekAndAverage(): void
    {
        $this->history->add('kid', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 12:00'));
        $this->history->add('sis', $this->ts('2026-03-10 10:00'), $this->ts('2026-03-10 11:00'));

        $trends = $this->service->trends([new User('kid'), new User('sis')], 30);

        $this->assertSame(30, $trends['days']);
        $this->assertSame(['kid', 'sis'], array_column($trends['children'], 'user'));
        $kid = $trends['children'][0];
        $this->assertCount(30, $kid['secondsByDate']);
        $this->assertSame(7200, $kid['secondsByDate']['2026-03-10']);
        $this->assertSame(7200, $kid['totalSeconds']);
        $this->assertSame(7200, $kid['last7Seconds']);
        $this->assertSame(240, $kid['averageSeconds']);
        $this->assertSame(3600, $trends['children'][1]['totalSeconds']);
    }

    public function testTrendsClampTheWindowAndOnlyTheLastWeekCountsForLast7(): void
    {
        $this->history->add('kid', $this->ts('2026-03-01 10:00'), $this->ts('2026-03-01 11:00'));

        $trends = $this->service->trends([new User('kid')], 5000);

        $this->assertSame(ActivityTrendService::MAX_DAYS, $trends['days']);
        $this->assertSame(3600, $trends['children'][0]['totalSeconds']);
        $this->assertSame(0, $trends['children'][0]['last7Seconds']);
    }

    public function testTrendsWithoutChildrenAreEmpty(): void
    {
        $this->assertSame(['days' => 30, 'children' => []], $this->service->trends([], 30));
    }
}
