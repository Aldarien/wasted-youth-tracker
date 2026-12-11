<?php

namespace Zieren\WYT\Application\Api\Read;

use DateTimeImmutable;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

/** GET /settings: the settings that apply to everyone. */
class SettingsReader
{
    public function __construct(
        private readonly ConfigRepositoryInterface $config,
        private readonly ClientConfigService $clientConfig,
        private readonly RetentionServiceInterface $retention
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $global = $this->config->getGlobalConfig();
        ksort($global, SORT_STRING);

        return [
            'global' => SettingsData::from($global),
            'access' => AccessScopeData::from($this->clientConfig->accessScope(null)),
            'unassigned_daily_minutes' => intdiv($this->clientConfig->getUnassignedDailySeconds(), 60),
            'retention' => $this->retention(),
            'client' => $this->client(),
        ];
    }

    /** @return array<string, int|null> */
    private function retention(): array
    {
        $status = $this->retention->getStatus();
        $timestamp = static fn (?DateTimeImmutable $time): ?int => $time?->getTimestamp();
        return [
            'days' => $status->days,
            'next_cutoff' => $timestamp($status->nextCutoff),
            'last_run_at' => $timestamp($status->lastRunAt),
            'last_cutoff' => $timestamp($status->lastCutoff),
        ];
    }

    /** @return array<string, mixed> what a PC with no child of its own is told */
    private function client(): array
    {
        $client = $this->clientConfig->getClientSettings();
        $settings = [];
        foreach ($client['settings'] as $key => $value) {
            $settings[] = ['key' => $key, 'value' => $value];
        }
        return [
            'settings' => $settings,
            'ignore_processes' => array_values($client['ignore_processes']),
            'watch_processes' => array_values($client['watch_processes']),
        ];
    }
}
