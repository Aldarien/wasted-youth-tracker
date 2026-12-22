<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Service\ClientPackageService;

/** GET /devices: the PCs, their Windows accounts and the installer on offer. */
class DevicesReader
{
    public function __construct(
        private readonly DeviceListQuery $deviceList,
        private readonly ClientPackageService $packages
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $devices = $this->deviceList->devices();

        return [
            'devices' => array_map(self::device(...), $devices),
            'unassigned_accounts' => array_map(
                AccountData::from(...),
                $this->deviceList->unassignedAccounts($devices)
            ),
            'client_package' => $this->clientPackage(),
        ];
    }

    /**
     * @param array<string, mixed> $device one of DeviceListQuery::devices()
     * @return array<string, mixed>
     */
    private static function device(array $device): array
    {
        return [
            'device_id' => $device['id'],
            'name' => $device['name'],
            'status' => $device['status'],
            'child' => $device['childId'],
            'created_at' => $device['createdAt'],
            'last_seen_at' => $device['lastSeenAt'],
            'client_version' => $device['clientVersion'],
            'outdated' => $device['outdated'],
            'update' => $device['update'],
            'update_version' => $device['updateVersion'],
            'uninstalled' => $device['uninstalled'],
            'accounts' => array_map(
                static fn (array $account): array => AccountData::from($account + ['deviceName' => $device['name']]),
                $device['accounts']
            ),
        ];
    }

    /** @return array<string, mixed>|null without the installer's path on the server */
    private function clientPackage(): ?array
    {
        $package = $this->packages->latest();
        return $package === null ? null : [
            'file_name' => $package->fileName,
            'version' => $package->version,
            'size' => $package->size,
            'modified_at' => $package->modifiedAt,
            'sha256' => $package->sha256,
            'kind' => $package->kind,
        ];
    }
}
