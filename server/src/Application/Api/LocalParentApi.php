<?php

namespace Zieren\WYT\Application\Api;

use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\TokenSettings;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\Read\ActivitiesReader;
use Zieren\WYT\Application\Api\Read\ActivityReader;
use Zieren\WYT\Application\Api\Read\AlertsReader;
use Zieren\WYT\Application\Api\Read\AuditReader;
use Zieren\WYT\Application\Api\Read\ChildReader;
use Zieren\WYT\Application\Api\Read\DevicesReader;
use Zieren\WYT\Application\Api\Read\OverviewReader;
use Zieren\WYT\Application\Api\Read\ReportReader;
use Zieren\WYT\Application\Api\Read\SettingsReader;
use Zieren\WYT\Application\Api\Read\SetupReader;
use Zieren\WYT\Application\Api\Read\SuggestionsReader;
use Zieren\WYT\Application\Api\Read\TrendsReader;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Query\ActivityExportRequest;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Application\Query\PatternPreviewQuery;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Domain\Clock;

/** The parent API answered from this server's own data. */
final class LocalParentApi implements ParentApi
{
    public function __construct(
        private readonly OverviewReader $overview,
        private readonly SetupReader $setup,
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
        private readonly ActivityExportRequest $exports,
        private readonly ActionCatalogue $catalogue,
        private readonly TokenSettings $tokenSettings,
        private readonly CommandBus $bus,
        private readonly Clock $clock
    ) {
    }

    public function perform(Caller $caller, string $action, array $input): void
    {
        $definition = $this->catalogue->find($action) ?? throw new UnknownAction($action);
        $now = $this->clock->now();
        // A caller that can never run it, whatever the input, is refused before the input is read.
        if (!$caller->mayEverRun($definition)) {
            throw new ActionForbidden($action);
        }
        $parsed = $definition->parse($input);
        if (!$caller->mayRun($definition, $parsed, $now)) {
            throw new ActionForbidden($action);
        }
        if ($caller->isToken()) {
            $scope = $this->tokenSettings->scopeOf($action);
            if ($scope !== null) {
                $this->tokenSettings->check($scope, $parsed['configKey'], $parsed['configValue'] ?? null);
            }
            $this->tokenSettings->checkMinutes($action, $parsed['minutes'] ?? null);
        }
        $this->bus->dispatch($definition->command($parsed));
    }

    public function actions(Caller $caller): array
    {
        $listed = [];
        foreach ($this->catalogue->all() as $definition) {
            if ($caller->mayEverRun($definition)) {
                $listed[] = $definition->describe();
            }
        }
        return $listed;
    }

    public function overview(): array
    {
        return $this->overview->read();
    }

    public function setup(): array
    {
        return $this->setup->read();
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

    public function openAlerts(?int $limit = null): array
    {
        return $this->alerts->open($limit);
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
