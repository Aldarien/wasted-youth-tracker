<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Report\ChildReport;
use Zieren\WYT\Application\Report\WeeklyReportQuery;

/** GET /report: the weekly report. */
class ReportReader
{
    public function __construct(private readonly WeeklyReportQuery $query)
    {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $report = $this->query->build();

        return [
            'from' => $report->from->getTimestamp(),
            'to' => $report->to->getTimestamp(),
            'children' => array_map(static fn (ChildReport $child): array => [
                'child' => $child->userId,
                'active_seconds' => $child->activeSeconds,
                'by_class' => $child->byClass,
                'top_sites' => $child->topSites,
            ], $report->children),
        ];
    }
}
