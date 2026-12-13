<?php

namespace Zieren\WYT\Application\Query;

use Zieren\WYT\Application\Api\ActivityExport;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * A parent asking for the activity history as CSV, from the console or the parent API. The request is
 * audited, although it only reads, because the export is bulk data.
 */
class ActivityExportRequest
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ActivityExportService $export,
        private readonly ActivityTrendService $trends,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly TokenIdentity $identity
    ) {
    }

    /**
     * @param string|null $childId null or empty: every child
     * @return ActivityExport|null null when there is no such child
     */
    public function open(?string $childId, int $days, ?int $parentId): ?ActivityExport
    {
        $days = $this->trends->clampDays($days);
        $ids = array_map(static fn ($u): string => $u->id, $this->users->findAll());
        if ($childId !== null && $childId !== '') {
            if (!in_array($childId, $ids, true)) {
                return null;
            }
            $ids = [$childId];
        }

        $now = $this->clock->now();
        $this->audit->record(
            $parentId,
            'ExportActivityCsv',
            count($ids) === 1 ? $ids[0] : 'all children',
            (string) json_encode(['days' => $days, 'children' => $ids]),
            $now->getTimestamp(),
            $this->identity->get()?->id
        );

        return new ActivityExport('activity-' . $now->format('Y-m-d') . '.csv', $this->export->lines($ids, $days));
    }
}
