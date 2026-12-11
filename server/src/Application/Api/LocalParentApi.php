<?php

namespace Zieren\WYT\Application\Api;

use Zieren\WYT\Application\Api\Read\ActivitiesReader;
use Zieren\WYT\Application\Api\Read\ActivityReader;
use Zieren\WYT\Application\Api\Read\AlertsReader;
use Zieren\WYT\Application\Api\Read\AuditReader;
use Zieren\WYT\Application\Api\Read\ChildReader;
use Zieren\WYT\Application\Api\Read\DevicesReader;
use Zieren\WYT\Application\Api\Read\OverviewReader;
use Zieren\WYT\Application\Api\Read\ReportReader;
use Zieren\WYT\Application\Api\Read\SettingsReader;
use Zieren\WYT\Application\Api\Read\SuggestionsReader;
use Zieren\WYT\Application\Api\Read\TrendsReader;
use Zieren\WYT\Application\Query\ActivityExport;
use Zieren\WYT\Application\Query\ActivityExportRequest;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Application\Query\PatternPreviewQuery;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;

/** The parent API answered from this server's own data. */
final class LocalParentApi implements ParentApi
{
    public function __construct(
        private readonly OverviewReader $overview,
        private readonly ChildReader $children,
        private readonly ActivityReader $activity,
        private readonly ActivitiesReader $activities,
        private readonly SettingsReader $settings,
        private readonly DevicesReader $devices,
        private readonly AlertsReader $alerts,
        private readonly TrendsReader $trends,
        private readonly ReportReader $report,
        private readonly SuggestionsReader $suggestions,
        private readonly AuditReader $audit,
        private readonly PatternPreviewQuery $patterns,
        private readonly ActivityExportRequest $exports
    ) {
    }

    public function overview(): array
    {
        return $this->overview->read();
    }

    public function child(string $id, int $historyPage): ?array
    {
        return $this->children->read($id, $historyPage);
    }

    public function activity(): array
    {
        return $this->activity->read();
    }

    public function activities(): array
    {
        return $this->activities->read();
    }

    public function settings(): array
    {
        return $this->settings->read();
    }

    public function devices(): array
    {
        return $this->devices->read();
    }

    public function alerts(): array
    {
        return $this->alerts->read();
    }

    public function trends(?int $days): array
    {
        return $this->trends->read($days);
    }

    public function report(): array
    {
        return $this->report->read();
    }

    public function suggestions(): array
    {
        return $this->suggestions->read();
    }

    public function audit(): array
    {
        return $this->audit->read();
    }

    public function patternPreview(array $query): array
    {
        return $this->patterns->preview($query);
    }

    public function patternCheck(string $regex): ?string
    {
        // The page says nothing about a field still empty; a caller here must learn it cannot be saved.
        return trim($regex) === '' ? WindowTitlePattern::EMPTY_REASON : $this->patterns->check($regex);
    }

    public function exportActivity(?string $childId, ?int $days, ?int $parentId): ?ActivityExport
    {
        return $this->exports->open($childId, $days ?? ActivityTrendService::DEFAULT_DAYS, $parentId);
    }
}
