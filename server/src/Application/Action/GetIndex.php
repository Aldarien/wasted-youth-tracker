<?php
namespace Zieren\WYT\Application\Action;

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
        return $this->view->render($response, 'index.twig', array_merge(
            $this->adminViewService->getPageData()->toArray(),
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
        ));
    }

    /** @return list<array<string, mixed>> devices with their Windows accounts */
    private function deviceViews(): array
    {
        $views = [];
        foreach ($this->devices?->all() ?? [] as $device) {
            $view = DeviceView::fromDevice($device)->toArray();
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
