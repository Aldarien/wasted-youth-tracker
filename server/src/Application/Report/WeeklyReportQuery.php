<?php

namespace Zieren\WYT\Application\Report;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * Time per class and top sites per child over the last 7 days (P4-1.1). Windows can overlap
 * (several titles are recorded at once), so every figure is the length of the union of its
 * intervals, never the sum of their lengths.
 */
class WeeklyReportQuery
{
    public const DAYS = 7;
    public const TOP_SITES = 10;

    public function __construct(
        private readonly Clock $clock,
        private readonly UserRepositoryInterface $users,
        private readonly ReportQueryRepositoryInterface $activity
    ) {
    }

    public function build(): WeeklyReport
    {
        $to = $this->clock->now();
        $from = $to->modify('-' . self::DAYS . ' days');
        $children = [];
        foreach ($this->users->findAll() as $user) {
            $all = [];
            $byClass = [];
            $names = [];
            $bySite = [];
            foreach ($this->activity->intervals($user->id, $from, $to) as $row) {
                $range = [$row['from'], $row['to']];
                $all[] = $range;
                $byClass[$row['classId']][] = $range;
                $names[$row['classId']] = $row['className'];
                if ($row['hostname'] !== null) {
                    $bySite[$row['hostname']][] = $range;
                }
            }
            $classes = [];
            foreach ($byClass as $classId => $ranges) {
                $classes[] = ['name' => $names[$classId], 'seconds' => self::unionSeconds($ranges)];
            }
            $sites = [];
            foreach ($bySite as $site => $ranges) {
                $sites[] = ['site' => (string) $site, 'seconds' => self::unionSeconds($ranges)];
            }
            usort($classes, static fn (array $a, array $b): int => [$b['seconds'], $a['name']] <=> [$a['seconds'], $b['name']]);
            usort($sites, static fn (array $a, array $b): int => [$b['seconds'], $a['site']] <=> [$a['seconds'], $b['site']]);
            $children[] = new ChildReport(
                $user->id,
                self::unionSeconds($all),
                $classes,
                array_slice($sites, 0, self::TOP_SITES)
            );
        }
        return new WeeklyReport($from, $to, $children);
    }

    /** @param list<array{int, int}> $ranges */
    public static function unionSeconds(array $ranges): int
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $total = 0;
        $end = null;
        foreach ($ranges as [$start, $stop]) {
            if ($end === null || $start > $end) {
                $total += $stop - $start;
                $end = $stop;
            } elseif ($stop > $end) {
                $total += $stop - $end;
                $end = $stop;
            }
        }
        return $total;
    }
}
