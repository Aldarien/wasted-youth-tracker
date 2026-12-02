<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\ClientDefaults;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

class ClientConfigService
{
    public function __construct(
        private readonly ConfigRepositoryInterface $configRepository
    ) {
    }

    /**
     * Legacy text format of GET /config.
     */
    public function getConfig(string $userId): string
    {
        $config = $this->configRepository->getClientConfig($userId);
        $response = [];
        foreach ($config as $k => $v) {
            $response[] = $k;
            $response[] = $v;
        }
        return implode("\n", $response);
    }

    /**
     * Daily allowance in seconds the client enforces for an `unassigned` account (the global key
     * `unassigned_daily_minutes`). A blank, negative or non-numeric value falls back to the default.
     */
    public function getUnassignedDailySeconds(): int
    {
        $value = $this->configRepository->getGlobalConfig()[ClientDefaults::UNASSIGNED_DAILY_MINUTES_KEY] ?? null;
        $valid = $value !== null && filter_var($value, FILTER_VALIDATE_INT) !== false && (int) $value >= 0;
        return ($valid ? (int) $value : ClientDefaults::UNASSIGNED_DAILY_MINUTES) * 60;
    }

    /**
     * Typed client settings for GET /v1/config. Global config merged with the child's
     * overrides when a user id is given, else the global (device-level) values; configured
     * values that are not non-negative integers fall back to the defaults.
     *
     * @return array{
     *   settings: array<string, int>,
     *   ignore_processes: string[],
     *   watch_processes: array<int, array{process: string, title: string}>
     * }
     */
    public function getClientSettings(?string $userId = null): array
    {
        $config = $userId === null
            ? $this->configRepository->getGlobalConfig()
            : $this->configRepository->getClientConfig($userId);

        $settings = [];
        foreach (ClientDefaults::settings() as $key => $default) {
            $value = $config[$key] ?? null;
            $valid = $value !== null && filter_var($value, FILTER_VALIDATE_INT) !== false && (int) $value >= 0;
            $settings[$key] = $valid ? (int) $value : $default;
        }

        $ignore = [];
        $watch = [];
        foreach ($config as $key => $value) {
            $key = (string) $key;
            $value = trim((string) $value);
            if (str_starts_with($key, 'ignore_process')) {
                if ($value !== '') {
                    $ignore[] = $value;
                }
            } elseif (str_starts_with($key, 'watch_process')) {
                $pos = strrpos($value, '=');
                if ($pos === false) {
                    continue;
                }
                $process = trim(substr($value, 0, $pos));
                $title = trim(substr($value, $pos + 1));
                if ($process !== '') {
                    $watch[] = ['process' => $process, 'title' => $title];
                }
            }
        }

        return [
            'settings' => $settings,
            'ignore_processes' => $ignore ?: ClientDefaults::IGNORE_PROCESSES,
            'watch_processes' => $watch,
        ];
    }
}
