<?php

namespace Zieren\WYT\Application\ViewModel;

/**
 * The devices and "Parent activity" blocks of the console from the answers of ParentApi::devices() and
 * ::audit(). The API gives raw facts under its own names (snake_case, the package size in bytes); the templates
 * read the keyed shapes of DeviceView, DeviceAccountView and the package, so this renames and nothing else.
 * Formatting and translation stay in Twig. Pure: no clock, no database.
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
