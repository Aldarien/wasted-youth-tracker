<?php

namespace Zieren\WYT\Application\ViewModel;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The devices, "Parent activity" and settings blocks of the console from the answers of ParentApi::devices(),
 * ::audit() and ::settings(). The API gives raw facts under its own names (snake_case, the package size in bytes,
 * settings as lists of key and value, times as unix seconds); the templates read the keyed shapes of DeviceView,
 * DeviceAccountView, the package, RetentionStatus and the config maps, so this renames and re-keys and nothing
 * else. Formatting and translation stay in Twig. Pure: no clock, no database.
 */
final class ConsoleBlocksPresenter
{
    /**
     * @param array<string, mixed> $answer the answer of ParentApi::devices()
     * @return array{devices: list<array<string, mixed>>, unassignedAccounts: list<array<string, mixed>>, clientPackage: array<string, mixed>|null}
     */
    public function devices(array $answer): array
    {
        return [
            'devices' => array_map(static fn (array $device): array => [
                'id' => $device['device_id'],
                'name' => $device['name'],
                'status' => $device['status'],
                'childId' => $device['child'],
                'createdAt' => $device['created_at'],
                'lastSeenAt' => $device['last_seen_at'],
                'clientVersion' => $device['client_version'],
                'outdated' => $device['outdated'],
                'update' => $device['update'],
                'updateVersion' => $device['update_version'],
                'uninstalled' => $device['uninstalled'],
                'accounts' => array_map(self::account(...), $device['accounts']),
            ], $answer['devices']),
            'unassignedAccounts' => array_map(
                static fn (array $account): array => self::account($account) + ['deviceName' => $account['device']],
                $answer['unassigned_accounts']
            ),
            'clientPackage' => self::package($answer['client_package']),
        ];
    }

    /**
     * @param array<string, mixed> $answer the answer of ParentApi::audit()
     * @return list<array<string, mixed>>
     */
    public function audit(array $answer): array
    {
        return array_map(static fn (array $entry): array => [
            'createdAt' => $entry['at'],
            'parentName' => $entry['parent'],
            'tokenName' => $entry['token'],
            'action' => $entry['action'],
            'subject' => $entry['subject'],
            'detail' => $entry['detail'],
        ], $answer['entries']);
    }

    /**
     * The tab of settings for everyone, the retention policy and the client settings.
     *
     * @param array<string, mixed> $answer the answer of ParentApi::settings()
     * @param DateTimeZone $zone the zone the retention dates are shown in (the one of the clock)
     * @return array{
     *     globalConfig: array<array-key, mixed>, accessScopes: list<array<string, mixed>>, unassignedDailyMinutes: int,
     *     retention: array<string, mixed>, clientSettings: array<string, mixed>
     * }
     */
    public function settings(array $answer, DateTimeZone $zone): array
    {
        $date = static fn (?int $time): ?DateTimeImmutable => $time === null ? null : (new DateTimeImmutable('@' . $time))->setTimezone($zone);
        return [
            'globalConfig' => self::keyed($answer['global']),
            // The page lists the scope of everyone only; the lists of a child are on the page of the child.
            'accessScopes' => [['id' => '', 'label' => 'Everyone'] + $answer['access']],
            'unassignedDailyMinutes' => $answer['unassigned_daily_minutes'],
            'retention' => [
                'days' => $answer['retention']['days'],
                'nextCutoff' => $date($answer['retention']['next_cutoff']),
                'lastRunAt' => $date($answer['retention']['last_run_at']),
                'lastCutoff' => $date($answer['retention']['last_cutoff']),
            ],
            'clientSettings' => [
                'settings' => self::keyed($answer['client']['settings']),
                'ignore_processes' => $answer['client']['ignore_processes'],
                'watch_processes' => $answer['client']['watch_processes'],
            ],
        ];
    }

    /**
     * @param list<array{key: string, value: mixed}> $settings
     * @return array<array-key, mixed>
     */
    private static function keyed(array $settings): array
    {
        $keyed = [];
        foreach ($settings as $setting) {
            $keyed[$setting['key']] = $setting['value'];
        }
        return $keyed;
    }

    /**
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    private static function account(array $account): array
    {
        return [
            'id' => $account['account_id'],
            'deviceId' => $account['device_id'],
            'sid' => $account['sid'],
            'name' => $account['name'],
            'mode' => $account['mode'],
            'childId' => $account['child'],
            'firstSeenAt' => $account['first_seen_at'],
            'lastSeenAt' => $account['last_seen_at'],
        ];
    }

    /**
     * @param array<string, mixed>|null $package
     * @return array<string, mixed>|null
     */
    private static function package(?array $package): ?array
    {
        return $package === null ? null : [
            'fileName' => $package['file_name'],
            'version' => $package['version'],
            'size' => $package['size'],
            'sizeMb' => round($package['size'] / 1048576, 1),
            'modifiedAt' => $package['modified_at'],
            'sha256' => $package['sha256'],
            'kind' => $package['kind'],
        ];
    }
}
