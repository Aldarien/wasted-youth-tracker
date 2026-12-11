<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /trends: the numbers behind the trend chart, without its drawing coordinates. */
class TrendsReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ActivityTrendService $trends
    ) {
    }

    /** @return array<string, mixed> */
    public function read(?int $days): array
    {
        $chart = $this->trends->getChart($this->users->findAll(), $days ?? ActivityTrendService::DEFAULT_DAYS);
        $secondsByDate = array_column($chart->series, 'secondsByDate', 'user');

        $children = [];
        foreach ($chart->comparison as $row) {
            $perDay = [];
            foreach ($secondsByDate[$row['user']] as $date => $seconds) {
                $perDay[] = ['date' => $date, 'seconds' => $seconds];
            }
            $children[] = [
                'child' => $row['user'],
                'total_seconds' => $row['totalSeconds'],
                'last_7_seconds' => $row['last7Seconds'],
                'average_seconds' => $row['averageSeconds'],
                'per_day' => $perDay,
            ];
        }
        return ['days' => $chart->days, 'children' => $children];
    }
}
