<?php
namespace Zieren\WYT\Application\Action;

use Zieren\WYT\Application\Service\ClientUpdateService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Audit\AuditLogQuery;
use Zieren\WYT\Application\ViewModel\DeviceView;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Application\ViewModel\DeviceAccountView;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;

class GetIndex
{
    public function __construct(
        private readonly Twig $view,
        private readonly AdminViewService $adminViewService,
        private readonly Clock $clock,
        private readonly ?RetentionServiceInterface $retention = null,
        private readonly ?ClientConfigService $clientConfigService = null,
        private readonly ?AuditLogQuery $auditLog = null,
        private readonly ?DeviceRepositoryInterface $devices = null,
        private readonly ?DeviceAccountRepositoryInterface $deviceAccounts = null,
        private readonly ?UninstallCodeRepositoryInterface $uninstallCodes = null,
        private readonly ?ClientPackageService $clientPackages = null
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'index.twig', $this->variables());
    }

    /**
     * Everything the console pages show; the page of one child (GetChildAction) reuses it.
     *
     * @return array<string, mixed>
     */
    public function variables(): array
    {
        $pageData = $this->adminViewService->getPageData();
        return array_merge(
            $pageData->toArray(),
            ['accessScopes' => $this->accessScopes($pageData->users)],
            [
                'pruneFromDate' => $this->clock->now(),
                'retention' => $this->retention?->getStatus(),
                'clientSettings' => $this->clientConfigService?->getClientSettings(),
                'auditEntries' => $this->auditLog?->latest(50) ?? [],
                'devices' => $devices = $this->deviceViews(),
                'clientPackage' => $this->clientPackages?->latest()?->toArray(),
                'unassignedAccounts' => $this->unassignedAccounts($devices),
                'unassignedDailyMinutes' => $this->clientConfigService === null
                    ? null
                    : intdiv($this->clientConfigService->getUnassignedDailySeconds(), 60),
            ]
        );
    }

    /**
     * Block and allow lists for the "Block & allow" tab: one block for everyone, one per child.
     *
     * @param \Zieren\WYT\Domain\Entity\User[] $users
     * @return list<array<string, mixed>>
     */
    private function accessScopes(array $users): array
    {
        if ($this->clientConfigService === null) {
            return [];
        }
        $scopes = [['id' => '', 'label' => 'Everyone'] + $this->clientConfigService->accessScope(null)];
        foreach ($users as $user) {
            $scopes[] = ['id' => $user->id, 'label' => $user->id] + $this->clientConfigService->accessScope($user->id);
        }
        return $scopes;
    }

    /** @return list<array<string, mixed>> devices with their Windows accounts */
    private function deviceViews(): array
    {
        $views = [];
        $latest = $this->clientPackages?->latest()?->version; // the installer on offer, to flag older clients
        $msi = $this->clientPackages?->latest(ClientPackageService::KIND_MSI)?->version;
        foreach ($this->devices?->all() ?? [] as $device) {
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
                && $this->uninstallCodes?->find($device->id)?->usedAt !== null;
            $view['accounts'] = array_map(
                static fn (DeviceAccount $a): array => DeviceAccountView::fromAccount($a)->toArray(),
                $device->id === null ? [] : ($this->deviceAccounts?->findByDevice($device->id) ?? [])
            );
            $views[] = $view;
        }
        return $views;
    }

    /**
     * Accounts waiting for a decision, with the name of the device they were seen on.
     *
     * @param list<array<string, mixed>> $devices
     * @return list<array<string, mixed>>
     */
    private function unassignedAccounts(array $devices): array
    {
        $names = [];
        foreach ($devices as $device) {
            $names[$device['id']] = $device['name'];
        }
        return array_map(
            static fn (DeviceAccount $a): array => DeviceAccountView::fromAccount($a)->toArray()
                + ['deviceName' => $names[$a->deviceId] ?? '(unknown device)'],
            $this->deviceAccounts?->findUnassigned() ?? []
        );
    }
}
