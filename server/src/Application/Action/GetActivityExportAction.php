<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Query\ActivityExportService;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Infrastructure\Http\GeneratorStream;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;

/** P4-3.4: streams the activity history as CSV. Reads are audited because the export is bulk data. */
final class GetActivityExportAction
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ActivityExportService $export,
        private readonly ActivityTrendService $trends,
        private readonly AuditLogger $audit,
        private readonly Clock $clock
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $days = $this->trends->clampDays((int) ($query['days'] ?? ActivityTrendService::DEFAULT_DAYS));
        $ids = array_map(static fn ($u): string => $u->id, $this->users->findAll());
        $requested = $query['user'] ?? '';
        if (is_string($requested) && $requested !== '') {
            if (!in_array($requested, $ids, true)) {
                return $response->withStatus(404);
            }
            $ids = [$requested];
        }

        $parentId = $request->getAttribute(RequireParentSession::PARENT_ID_ATTRIBUTE);
        $now = $this->clock->now();
        $this->audit->record(
            is_int($parentId) ? $parentId : null,
            'ExportActivityCsv',
            count($ids) === 1 ? $ids[0] : 'all children',
            (string) json_encode(['days' => $days, 'children' => $ids]),
            $now->getTimestamp()
        );

        return $response
            ->withBody(new GeneratorStream($this->export->lines($ids, $days)))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="activity-' . $now->format('Y-m-d') . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
