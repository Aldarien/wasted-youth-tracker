<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Zieren\WYT\Application\Report\WeeklyReportQuery;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\PdoReportQueryRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoUserRepository;

final class WeeklyReportQueryTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private WeeklyReportQuery $query;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new DateTimeImmutable('2025-03-12 12:00:00', new DateTimeZone('UTC')));
        $this->now = $this->clock->now()->getTimestamp();
        $this->query = new WeeklyReportQuery(
            $this->clock,
            new PdoUserRepository($this->connection),
            new PdoReportQueryRepository($this->connection)
        );
        (new PdoUserRepository($this->connection))->save(new User('alex'));
        $this->connection->insert('classes', ['id' => 2, 'name' => 'Games']);
    }

    private function activity(int $from, int $to, int $classId, string $title, ?string $host = null): void
    {
        $this->connection->insert('activity', [
            'user' => 'alex', 'seq' => 1, 'from_ts' => $from, 'to_ts' => $to,
            'class_id' => $classId, 'title' => $title, 'hostname' => $host,
        ]);
    }

    public function testTimePerClassAndTopSitesOverSevenDays(): void
    {
        $this->activity($this->now - 7200, $this->now - 3600, 2, 'Minecraft');
        $this->activity($this->now - 3600, $this->now - 3000, 1, 'Tab', 'youtube.com');
        $this->activity($this->now - 3000, $this->now - 2900, 1, 'Tab', 'wikipedia.org');
        $this->activity($this->now - 3000, $this->now - 2900, 1, 'Tab2', 'youtube.com');

        $report = $this->query->build();

        $this->assertCount(1, $report->children);
        $child = $report->children[0];
        $this->assertSame('alex', $child->userId);
        $this->assertSame([['name' => 'Games', 'seconds' => 3600], ['name' => 'Default', 'seconds' => 700]], $this->names($child->byClass));
        $this->assertSame(
            [['site' => 'youtube.com', 'seconds' => 700], ['site' => 'wikipedia.org', 'seconds' => 100]],
            $child->topSites
        );
        $this->assertSame(4300, $child->activeSeconds);
    }

    public function testOverlappingWindowsAreCountedOnce(): void
    {
        $this->activity($this->now - 1000, $this->now - 400, 2, 'A');
        $this->activity($this->now - 800, $this->now - 200, 2, 'B');

        $this->assertSame(800, $this->query->build()->children[0]->activeSeconds);
    }

    public function testActivityIsClippedToTheLastSevenDays(): void
    {
        $weekAgo = $this->now - 7 * 86400;
        $this->activity($weekAgo - 600, $weekAgo + 300, 2, 'Old');
        $this->activity($weekAgo - 5000, $weekAgo - 4000, 2, 'TooOld');

        $this->assertSame(300, $this->query->build()->children[0]->activeSeconds);
    }

    public function testChildWithoutActivityIsListedEmpty(): void
    {
        $child = $this->query->build()->children[0];

        $this->assertSame(0, $child->activeSeconds);
        $this->assertSame([], $child->byClass);
    }

    /**
     * @param list<array{name: string, seconds: int}> $rows
     * @return list<array{name: string, seconds: int}>
     */
    private function names(array $rows): array
    {
        return $rows;
    }
}
