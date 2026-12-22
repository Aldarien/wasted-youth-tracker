<?php

namespace Zieren\WYT\Application\ViewModel;

use DateTimeImmutable;
use DateTimeZone;
use Zieren\WYT\Application\Query\ActivityHistoryService;

/**
 * The activity feed of the console (recent window titles, apps not sorted yet, sites today) from the answer of
 * ParentApi::activity(). The API gives raw facts (the child as `child`, times as unix seconds); the templates read the
 * rows of DashboardView, so this renames and writes out the time of a window and its duration label. Pure: no clock,
 * no database.
 */
final class ConsoleFeedPresenter
{
    /**
     * @param array<string, mixed> $answer the answer of ParentApi::activity()
     * @param DateTimeZone $zone the zone the time of a window is shown in (the one of the clock)
     * @return array{recentActivity: list<array<string, mixed>>, unclassified: list<array<string, mixed>>, perSite: list<array<string, mixed>>}
     */
    public function feed(array $answer, DateTimeZone $zone): array
    {
        return [
            'recentActivity' => array_map(static fn (array $row): array => [
                'user' => $row['child'],
                'from' => $row['from'],
                'to' => $row['to'],
                'time' => (new DateTimeImmutable('@' . $row['from']))->setTimezone($zone)->format('H:i'),
                'duration' => ActivityHistoryService::durationLabel($row['to'] - $row['from']),
                'class' => $row['class'],
                'title' => $row['title'],
                'site' => $row['site'],
                'device' => $row['device'],
                'process' => $row['process'],
                'path' => $row['path'],
                'url' => $row['url'],
            ], $answer['recent']),
            'unclassified' => array_map(static fn (array $row): array => [
                'user' => $row['child'],
                'app' => $row['app'],
                'seconds' => $row['seconds'],
                'title' => $row['title'],
                'titles' => $row['titles'],
                'lastSeen' => date('Y-m-d H:i:s', $row['last_seen_at']),
                'lastSeenAt' => $row['last_seen_at'],
                'devices' => $row['devices'],
                'programs' => $row['programs'],
            ], $answer['unclassified']),
            'perSite' => array_map(static fn (array $row): array => [
                'user' => $row['child'],
                'site' => $row['site'],
                'seconds' => $row['seconds'],
                'lastSeen' => $row['last_seen_at'],
                'devices' => $row['devices'],
                'programs' => $row['programs'],
            ], $answer['sites']),
        ];
    }
}
