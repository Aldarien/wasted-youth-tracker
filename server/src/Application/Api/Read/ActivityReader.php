<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\DashboardQueryService;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /activity: the recent, not yet sorted and per site lists of the console. */
class ActivityReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DashboardQueryService $dashboard
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $view = $this->dashboard->getView($this->users->findAll());

        return [
            'recent' => array_values(array_map(static fn (array $row): array => [
                'child' => $row['user'],
                'from' => $row['from'],
                'to' => $row['to'],
                'class' => $row['class'],
                'title' => $row['title'],
                'site' => $row['site'],
                'device' => $row['device'],
                'process' => $row['process'],
                'path' => $row['path'],
                'url' => $row['url'],
            ], $view->recentActivity)),
            'unclassified' => array_values(array_map(static fn (array $row): array => [
                'child' => $row['user'],
                'app' => $row['app'],
                'seconds' => $row['seconds'],
                'title' => $row['title'],
                'titles' => $row['titles'],
                'last_seen_at' => $row['lastSeenAt'],
                'devices' => $row['devices'],
                'programs' => array_values($row['programs']),
            ], $view->unclassified)),
            'sites' => array_values(array_map(static fn (array $row): array => [
                'child' => $row['user'],
                'site' => $row['site'],
                'seconds' => $row['seconds'],
                'last_seen_at' => $row['lastSeen'],
                'devices' => $row['devices'],
                'programs' => array_values($row['programs']),
            ], $view->perSite)),
        ];
    }
}
