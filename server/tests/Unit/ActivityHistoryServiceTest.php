<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Query\ActivityHistoryService;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\FakeActivityHistoryRepository;

class ActivityHistoryServiceTest extends TestCase
{
    private FakeActivityHistoryRepository $repo;
    private ActivityHistoryService $service;

    protected function setUp(): void
    {
        $this->repo = new FakeActivityHistoryRepository();
        $this->service = new ActivityHistoryService(
            new FrozenClock($this->at('2026-03-10 12:00:00')),
            $this->repo
        );
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('America/Santiago'));
    }

    /** @return array{from: int, to: int, class: string, title: string, hostname: ?string, device: ?string} */
    private function row(string $time, int $seconds = 120): array
    {
        $ts = $this->at($time)->getTimestamp();
        return ['from' => $ts, 'to' => $ts + $seconds, 'class' => 'Games', 'title' => $time,
            'hostname' => null, 'device' => 'Study PC', 'process' => 'game.exe', 'path' => null, 'url' => null];
    }

    public function testRowsAreGroupedByDayInTheClocksZone(): void
    {
        // 23:30 in Santiago is already the next day in UTC.
        $this->repo->newest = [$this->row('2026-03-10 00:10:00', 10), $this->row('2026-03-09 23:30:00')];

        $days = $this->service->page('kid', 1)['days'];

        $this->assertSame(['2026-03-10', '2026-03-09'], array_keys($days));
        $this->assertSame('00:10', $days['2026-03-10'][0]['time']);
        $this->assertSame('less than 1 min', $days['2026-03-10'][0]['duration']);
        $this->assertSame('23:30', $days['2026-03-09'][0]['time']);
        $this->assertSame('2 min', $days['2026-03-09'][0]['duration']);
        $this->assertSame('Study PC', $days['2026-03-09'][0]['device']);
        $this->assertSame('game.exe', $days['2026-03-09'][0]['process']);
    }

    public function testEntriesKeepTheInstantsOfTheRow(): void
    {
        $this->repo->newest = [$this->row('2026-03-10 10:00:00')];

        $entry = $this->service->page('kid', 1)['days']['2026-03-10'][0];

        $start = $this->at('2026-03-10 10:00:00')->getTimestamp();
        $this->assertSame($start, $entry['from']);
        $this->assertSame($start + 120, $entry['to']);
    }

    public function testNinetyDaysAreAskedFor(): void
    {
        $this->service->page('kid', 1);

        $this->assertSame($this->at('2025-12-11 00:00:00')->getTimestamp(), $this->repo->newestCalls[0]['from']);
    }

    public function testPagesHoldAHundredRowsAndSayWhetherThereAreOlderOnes(): void
    {
        $this->repo->newest = array_fill(0, 101, $this->row('2026-03-10 10:00:00'));

        $first = $this->service->page('kid', 1);
        $second = $this->service->page('kid', 2);

        $this->assertTrue($first['hasOlder']);
        $this->assertCount(100, $first['days']['2026-03-10']);
        $this->assertFalse($second['hasOlder']);
        $this->assertCount(1, $second['days']['2026-03-10']);
        $this->assertSame(100, $this->repo->newestCalls[1]['offset']);
    }

    public function testAPageBelowOneIsTheFirst(): void
    {
        $this->assertSame(1, $this->service->page('kid', -3)['page']);
    }
}
