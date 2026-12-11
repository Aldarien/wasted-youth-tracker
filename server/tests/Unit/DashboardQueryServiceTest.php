<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Query\DashboardQueryService;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\OverrideRepositoryInterface;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Domain\Service\TimeCalculationService;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\FakeActivityQueryRepository;

class DashboardQueryServiceTest extends TestCase
{
    private const NOW = '2026-03-10 12:00:00';

    private FrozenClock $clock;
    private FakeActivityQueryRepository $activity;
    private DashboardQueryService $service;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable(self::NOW));
        $this->activity = new FakeActivityQueryRepository();
        $this->service = new DashboardQueryService(
            $this->clock,
            $this->activity,
            $this->createStub(ClassRepositoryInterface::class),
            $this->createStub(LimitRepositoryInterface::class),
            $this->createStub(ConfigRepositoryInterface::class),
            $this->createStub(OverrideRepositoryInterface::class),
            $this->createStub(ClassLimitMappingRepositoryInterface::class),
            new TimeCalculationService($this->clock, new SlotParser($this->clock))
        );
    }

    private function ts(string $time, string $date = '2026-03-10'): int
    {
        return (new DateTimeImmutable("$date $time"))->getTimestamp();
    }

    private function nowTs(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** P0-2.2: live threshold is sample interval (default 15) + 30 seconds. */
    public function testChildWithNoActivityIsNeverSeenAndNotLive(): void
    {
        $child = $this->service->getView([new User('kid')])->children['kid'];

        $this->assertNull($child->lastSeen);
        $this->assertFalse($child->isLive);
        $this->assertNull($child->nowTitle);
    }

    public function testChildSeenExactlyAtThresholdIsLive(): void
    {
        $this->activity->titleSequence['kid'] = [
            [$this->nowTs() - 100, $this->nowTs() - 45, 'Games', 'Roblox', 'roblox.com'],
        ];

        $child = $this->service->getView([new User('kid')])->children['kid'];

        $this->assertTrue($child->isLive);
        $this->assertSame('Roblox', $child->nowTitle);
        $this->assertSame('Games', $child->nowClass);
        $this->assertSame('roblox.com', $child->nowSite);
    }

    public function testChildSeenJustPastThresholdIsNotLive(): void
    {
        $this->activity->titleSequence['kid'] = [
            [$this->nowTs() - 100, $this->nowTs() - 46, 'Games', 'Roblox', 'roblox.com'],
        ];

        $child = $this->service->getView([new User('kid')])->children['kid'];

        $this->assertFalse($child->isLive);
        $this->assertNull($child->nowTitle);
        $this->assertNotNull($child->lastSeen);
    }

    /** P0-2.3: per-site seconds are clipped to today and to "now". */
    public function testPerSiteSecondsAreClippedToTodayAndNow(): void
    {
        $this->activity->titleSequence['kid'] = [
            // Runs past "now": only the 60 seconds before 12:00 count.
            [$this->ts('11:59:00'), $this->ts('12:05:00'), 'Video', 'Clip', 'video.example'],
            // Started yesterday: only the hour after midnight counts.
            [$this->ts('23:00:00', '2026-03-09'), $this->ts('01:00:00'), 'Video', 'Late', 'late.example'],
        ];

        $perSite = $this->bySite($this->service->getView([new User('kid')])->perSite);

        $this->assertSame(60, $perSite['video.example']['seconds']);
        $this->assertSame(3600, $perSite['late.example']['seconds']);
    }

    public function testRowsWithoutHostnameAreNotCountedPerSite(): void
    {
        $this->activity->titleSequence['kid'] = [
            [$this->ts('11:00:00'), $this->ts('11:10:00'), 'Work', 'Doc', null],
            [$this->ts('10:00:00'), $this->ts('10:10:00'), 'Work', 'Doc 2', ''],
        ];

        $this->assertSame([], $this->service->getView([new User('kid')])->perSite);
    }

    /** P0-2.4: seconds add up per hostname and lastSeen is the latest end timestamp. */
    public function testPerSiteSumsSecondsAndKeepsLatestEnd(): void
    {
        $this->activity->titleSequence['kid'] = [
            [$this->ts('11:45:00'), $this->ts('11:50:00'), 'Video', 'B', 'site.example'],
            [$this->ts('11:00:00'), $this->ts('11:30:00'), 'Video', 'A', 'site.example'],
        ];

        $perSite = $this->bySite($this->service->getView([new User('kid')])->perSite);

        $this->assertSame(1800 + 300, $perSite['site.example']['seconds']);
        $this->assertSame($this->ts('11:50:00'), $perSite['site.example']['lastSeen']);
    }

    /** P0-2.5: the second user's queries use the original window, not a loop variable. */
    public function testEveryUserIsQueriedWithTheSameWindow(): void
    {
        $this->activity->titleSequence['a'] = [
            [$this->ts('11:00:00'), $this->ts('11:10:00'), 'Work', 'Doc', 'a.example'],
        ];
        $this->activity->titleSequence['b'] = [
            [$this->ts('11:00:00'), $this->ts('11:10:00'), 'Work', 'Doc', 'b.example'],
        ];

        $this->service->getView([new User('a'), new User('b')]);

        $expectedFrom = $this->clock->now()->modify('-1 day')->getTimestamp();
        $this->assertCount(2, $this->activity->titleSequenceCalls);
        foreach ($this->activity->titleSequenceCalls as $call) {
            $this->assertSame($expectedFrom, $call['from']->getTimestamp(), "titles for {$call['user']}");
        }
        foreach ($this->activity->topUnclassifiedCalls as $call) {
            $this->assertSame($expectedFrom, $call['from']->getTimestamp(), "unclassified for {$call['user']}");
        }
    }

    /** Several windows of one app (a browser with many tabs) are one unsorted line, biggest app first. */
    public function testUnclassifiedWindowsAreGroupedByApp(): void
    {
        $this->activity->topUnclassified['a'] = [
            [61, 'Wasted Youth Tracker - Admin — LibreWolf', '2026-12-02 17:35:20', $this->ts('17:35:20', '2026-12-02')],
            [15, 'LibreWolf', '2026-12-02 17:34:49', $this->ts('17:34:49', '2026-12-02')],
            [1867, 'asdf at DuckDuckGo — LibreWolf', '2026-12-02 17:28:34', $this->ts('17:28:34', '2026-12-02')],
            [120, 'Notes - Editor Pro', '2026-12-02 17:00:00', $this->ts('17:00:00', '2026-12-02')],
        ];

        $rows = $this->service->getView([new User('a')])->unclassified;

        $this->assertCount(2, $rows);
        $this->assertSame('LibreWolf', $rows[0]['app']);
        $this->assertSame(61 + 15 + 1867, $rows[0]['seconds']);
        $this->assertCount(3, $rows[0]['titles']);
        $this->assertSame('2026-12-02 17:35:20', $rows[0]['lastSeen']);
        $this->assertSame('Editor Pro', $rows[1]['app']);
    }

    /** The API sends instants: the same "last seen" the pages print, as Unix seconds. */
    public function testLastSeenIsAlsoGivenAsATimestamp(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Santiago');
        try {
            $this->setUp();
            $this->activity->titleSequence['kid'] = [[$this->ts('09:05:00'), $this->ts('09:06:00'), 'Games', 'A', null]];
            $this->activity->topUnclassified['kid'] = [[60, 'LibreWolf', '2026-03-10 09:06:00', $this->ts('09:06:00')]];

            $view = $this->service->getView([new User('kid')]);

            $this->assertSame($this->ts('09:06:00'), $view->children['kid']->lastSeenAt);
            $this->assertSame($this->ts('09:06:00'), $view->unclassified[0]['lastSeenAt']);
            $this->assertNull($this->service->getView([new User('other')])->children['other']->lastSeenAt);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** When daylight saving ends an hour repeats, so a local time string cannot say which instant it was. */
    public function testUnclassifiedLastSeenAtIsTheRecordedInstantInTheRepeatedHour(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Santiago');
        try {
            $this->setUp();
            $early = (new DateTimeImmutable('2026-04-05 02:50:00 UTC'))->getTimestamp(); // first 23:50
            $late = (new DateTimeImmutable('2026-04-05 03:10:00 UTC'))->getTimestamp(); // second 23:10
            $this->assertSame('23:50 23:10', date('H:i', $early) . ' ' . date('H:i', $late));
            $this->activity->topUnclassified['kid'] = [
                [60, 'A — LibreWolf', '2026-04-04 23:10:00', $late],
                [60, 'B — LibreWolf', '2026-04-04 23:50:00', $early],
            ];

            $rows = $this->service->getView([new User('kid')])->unclassified;

            $this->assertSame($late, $rows[0]['lastSeenAt']);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** P0-2.6: recent activity feed is capped at 50 rows per child and formatted for humans. */
    public function testRecentActivityIsCappedAtFiftyRowsPerChild(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = [$this->ts('10:00:00') + $i * 60, $this->ts('10:00:30') + $i * 60, 'Work', "T$i", null];
        }
        $this->activity->titleSequence['kid'] = $rows;

        $feed = $this->service->getView([new User('kid')])->recentActivity;

        $this->assertCount(50, $feed);
    }

    public function testRecentActivityTimeIsInTheAppTimeZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Santiago');
        try {
            $this->setUp();
            $this->activity->titleSequence['kid'] = [
                [$this->ts('09:05:00'), $this->ts('09:06:00'), 'Games', 'A', null],
            ];

            $feed = $this->service->getView([new User('kid')])->recentActivity;

            $this->assertSame('09:05', $feed[0]['time']);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testRecentActivityFormatsTimeAndDuration(): void
    {
        $this->activity->titleSequence['kid'] = [
            [$this->ts('09:05:00'), $this->ts('09:05:29'), 'Games', 'Short', null],
            [$this->ts('08:00:00'), $this->ts('08:01:30'), 'Games', 'Long', 'g.example'],
        ];

        $feed = $this->service->getView([new User('kid')])->recentActivity;

        $this->assertSame('less than 1 min', $feed[0]['duration']);
        $this->assertSame('09:05', date('H:i', $feed[0]['from']));
        $this->assertSame(date('H:i', $this->ts('09:05:00')), $feed[0]['time']);
        $this->assertSame('2 min', $feed[1]['duration']);
        $this->assertSame('g.example', $feed[1]['site']);
        $this->assertSame('kid', $feed[1]['user']);
    }

    /** Before the allowed hours the budget says when they open, not just "0 min left". */
    public function testABudgetOutsideItsTimeWindowSaysWhenItOpens(): void
    {
        $before = $this->budgetAt('2026-03-10 12:00:00', '17:00-19:00');
        $this->assertSame(1, $before->limitId);
        $this->assertSame('17:00', $before->opensAt);
        $this->assertSame(0, $before->remainingSeconds);

        $this->assertNull($this->budgetAt('2026-03-10 18:00:00', '17:00-19:00')->opensAt, 'inside the window');
        $this->assertNull($this->budgetAt('2026-03-10 20:00:00', '17:00-19:00')->opensAt, 'no window left today');
        $this->assertNull($this->budgetAt('2026-03-10 12:00:00', null)->opensAt, 'no windows at all');
    }

    private function budgetAt(string $now, ?string $times): \Zieren\WYT\Application\ViewModel\BudgetStatusView
    {
        $clock = new FrozenClock(new DateTimeImmutable($now));
        $limits = $this->createStub(LimitRepositoryInterface::class);
        $limits->method('findByUser')->willReturn([new \Zieren\WYT\Domain\Entity\Limit(1, 'kid', 'Total')]);
        $config = $this->createStub(ConfigRepositoryInterface::class);
        $config->method('getLimitConfig')->willReturn(array_filter(['minutes_day' => '30', 'times' => $times]));
        $service = new DashboardQueryService(
            $clock,
            $this->activity,
            $this->createStub(ClassRepositoryInterface::class),
            $limits,
            $config,
            $this->createStub(OverrideRepositoryInterface::class),
            $this->createStub(ClassLimitMappingRepositoryInterface::class),
            new TimeCalculationService($clock, new SlotParser($clock))
        );

        return $service->getView([new User('kid')])->children['kid']->budgets[0];
    }

    /**
     * @param array<int, array{user: string, site: string, seconds: int, lastSeen: int}> $rows
     * @return array<string, array{user: string, site: string, seconds: int, lastSeen: int}>
     */
    private function bySite(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row['site']] = $row;
        }
        return $result;
    }
}
