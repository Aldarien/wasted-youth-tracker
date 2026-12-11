<?php

namespace Zieren\WYT\Application\Query;

use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\ClientUpdateService;
use Zieren\WYT\Application\ViewModel\DeviceAccountView;
use Zieren\WYT\Application\ViewModel\DeviceView;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;

/** The devices and their Windows accounts, as the console and the parent API list them. */
class DeviceListQuery
{
    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly DeviceAccountRepositoryInterface $accounts,
        private readonly UninstallCodeRepositoryInterface $uninstallCodes,
        private readonly ClientPackageService $packages
    ) {
    }

    /** @return list<array<string, mixed>> devices with their Windows accounts */
    public function devices(): array
    {
        $views = [];
        $latest = $this->packages->latest()?->version; // the installer on offer, to flag older clients
        $msi = $this->packages->latest(ClientPackageService::KIND_MSI)?->version;
        foreach ($this->devices->all() as $device) {
            $view = DeviceView::fromDevice($device)->toArray();
            $view['outdated'] = $device->isOlderThan($latest);
            // Updating from here: offer the MSI's version, or say it is on its way.
            $view['update'] = match (true) {
                $device->isRevoked() || !$device->isOlderThan($msi) => null,
                !ClientUpdateService::canSelfUpdate($device->clientVersion) => 'manual',
                $device->updateVersion === $msi => 'approved',
                default => 'available',
            };
            $view['updateVersion'] = $msi;
            $view['uninstalled'] = $device->isRevoked() && $device->id !== null
                && $this->uninstallCodes->find($device->id)?->usedAt !== null;
            $view['accounts'] = array_map(
                static fn (DeviceAccount $a): array => DeviceAccountView::fromAccount($a)->toArray(),
                $device->id === null ? [] : $this->accounts->findByDevice($device->id)
            );
            $views[] = $view;
        }
        return $views;
    }

    /**
     * The Windows accounts given to one child, with the name of their device.
     *
     * @param list<array<string, mixed>> $devices
     * @return list<array<string, mixed>>
     */
    public function childAccounts(array $devices, string $childId): array
    {
        $accounts = [];
        foreach ($devices as $device) {
            foreach ($device['accounts'] as $account) {
                if ($account['childId'] === $childId) {
                    $accounts[] = $account + ['deviceName' => $device['name']];
                }
            }
        }
        return $accounts;
    }

    /**
     * Accounts waiting for a decision, with the name of the device they were seen on.
     *
     * @param list<array<string, mixed>> $devices
     * @return list<array<string, mixed>>
     */
    public function unassignedAccounts(array $devices): array
    {
        $names = [];
        foreach ($devices as $device) {
            $names[$device['id']] = $device['name'];
        }
        return array_map(
            static fn (DeviceAccount $a): array => DeviceAccountView::fromAccount($a)->toArray()
                + ['deviceName' => $names[$a->deviceId] ?? '(unknown device)'],
            $this->accounts->findUnassigned()
        );
    }
}
