<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Domain\ClientDefaults;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

class ClientConfigService
{
    public function __construct(
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly ?Clock $clock = null
    ) {
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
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
     * The lists and switches as set at one level, for the admin screen: `$userId` null is the level
     * of everyone, else that child's own entries (not merged with the global ones).
     *
     * @return array{
     *   lists: array<string, list<array{key: string, pattern: string}>>,
     *   only_allowed_sites: bool, only_allowed_apps: bool, time_up: string, on_return: string
     * }
     */
    public function accessScope(?string $userId = null): array
    {
        $config = $userId === null ? $this->configRepository->getGlobalConfig() : $this->configRepository->getUserConfig($userId);
        $lists = [];
        $now = $this->now();
        foreach (['block_site', 'allow_site', 'block_app', 'allow_app', 'except_site', 'except_app'] as $name) {
            [$mode, $kind] = explode('_', $name);
            $lists[$name] = [];
            foreach ($config as $key => $value) {
                if (AccessRule::isKey((string) $key, $mode, $kind)) {
                    $parsed = AccessRule::parseStored((string) $value);
                    if ($mode === AccessRule::MODE_EXCEPT && ($parsed['until'] ?? 0) <= $now) {
                        continue; // over: nothing to show
                    }
                    $lists[$name][] = ['key' => (string) $key, 'pattern' => $parsed['pattern'], 'until' => $parsed['until']];
                }
            }
            usort($lists[$name], static fn (array $a, array $b): int => strcmp($a['pattern'], $b['pattern']));
        }
        $flag = static fn (string $key): bool => in_array(strtolower(trim((string) ($config[$key] ?? ''))), ['1', 'true', 'yes', 'on'], true);
        return [
            'lists' => $lists,
            'only_allowed_sites' => $flag('only_allowed_sites'),
            'only_allowed_apps' => $flag('only_allowed_apps'),
            'time_up' => strtolower(trim((string) ($config['time_up_action'] ?? ''))),
            'on_return' => strtolower(trim((string) ($config['return_action'] ?? ''))),
        ];
    }

    /** What happens to the PC when the time is up, and when the child comes back after that. */
    public const TIME_UP_ACTIONS = ['none', 'lock', 'logoff'];
    public const RETURN_ACTIONS = ['none', 'lock', 'logoff', 'shutdown'];

    /**
     * Block and allow lists of sites and apps for GET /v1/config: the global entries plus the
     * child's own (when a user id is given), and the two "only what is allowed" switches.
     *
     * @return array{
     *   block_sites: string[], allow_sites: string[], block_apps: string[], allow_apps: string[],
     *   except_sites: string[], except_apps: string[],
     *   only_allowed_sites: bool, only_allowed_apps: bool, expires_at: ?int
     * }
     */
    public function getAccess(?string $userId = null): array
    {
        $config = $userId === null
            ? $this->configRepository->getGlobalConfig()
            : $this->configRepository->getClientConfig($userId);
        $now = $this->now();
        $expires = [];
        $list = static function (string $mode, string $kind) use ($config, $now, &$expires): array {
            $out = [];
            foreach ($config as $key => $value) {
                if (!AccessRule::isKey((string) $key, $mode, $kind)) {
                    continue;
                }
                $parsed = AccessRule::parseStored((string) $value);
                if ($parsed['pattern'] === '') {
                    continue;
                }
                if ($mode === AccessRule::MODE_EXCEPT) {
                    if (($parsed['until'] ?? 0) <= $now) {
                        continue;
                    }
                    $expires[] = $parsed['until'];
                }
                $out[] = $parsed['pattern'];
            }
            sort($out);
            return array_values(array_unique($out));
        };
        $flag = static fn (string $key): bool => in_array(strtolower(trim((string) ($config[$key] ?? ''))), ['1', 'true', 'yes', 'on'], true);
        $access = [
            'block_sites' => $list('block', 'site'),
            'allow_sites' => $list('allow', 'site'),
            'block_apps' => $list('block', 'app'),
            'allow_apps' => $list('allow', 'app'),
            'except_sites' => $list('except', 'site'),
            'except_apps' => $list('except', 'app'),
            'only_allowed_sites' => $flag('only_allowed_sites'),
            'only_allowed_apps' => $flag('only_allowed_apps'),
        ];
        // The client asks again when the first exception ends, so it stops applying on time.
        $access['expires_at'] = $expires === [] ? null : min($expires);
        return $access;
    }

    /**
     * What the client does at the end of the time (config keys `time_up_action`, `return_action`).
     * An unknown value is treated as `none`: a typo never logs anybody off.
     *
     * @return array{time_up: string, on_return: string}
     */
    public function getEnforcement(?string $userId = null): array
    {
        $config = $userId === null
            ? $this->configRepository->getGlobalConfig()
            : $this->configRepository->getClientConfig($userId);
        $pick = static function (string $key, array $allowed) use ($config): string {
            $value = strtolower(trim((string) ($config[$key] ?? 'none')));
            return in_array($value, $allowed, true) ? $value : 'none';
        };
        return [
            'time_up' => $pick('time_up_action', self::TIME_UP_ACTIONS),
            'on_return' => $pick('return_action', self::RETURN_ACTIONS),
        ];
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
