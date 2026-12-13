<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /trends: the numbers behind the trend chart; the drawing is the page's (TrendChartPresenter). */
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
        $trends = $this->trends->trends($this->users->findAll(), $days ?? ActivityTrendService::DEFAULT_DAYS);

        $children = [];
        foreach ($trends['children'] as $row) {
            $perDay = [];
            foreach ($row['secondsByDate'] as $date => $seconds) {
                $perDay[] = ['date' => $date, 'seconds' => $seconds];
            }
            $children[] = [
                'id' => $row['user'],
                'total_seconds' => $row['totalSeconds'],
                'last_7_seconds' => $row['last7Seconds'],
                'average_seconds' => $row['averageSeconds'],
                'per_day' => $perDay,
            ];
        }
        return ['days' => $trends['days'], 'children' => $children];
    }
}
