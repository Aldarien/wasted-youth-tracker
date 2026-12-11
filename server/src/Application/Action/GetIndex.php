<?php
namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Audit\AuditLogQuery;
use Zieren\WYT\Domain\Clock;

class GetIndex
{
    public function __construct(
        private readonly Twig $view,
        private readonly AdminViewService $adminViewService,
        private readonly Clock $clock,
        private readonly ?RetentionServiceInterface $retention = null,
        private readonly ?ClientConfigService $clientConfigService = null,
        private readonly ?AuditLogQuery $auditLog = null,
        private readonly ?DeviceListQuery $deviceList = null,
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
                'devices' => $devices = $this->deviceList?->devices() ?? [],
                'clientPackage' => $this->clientPackages?->latest()?->toArray(),
                'unassignedAccounts' => $this->deviceList?->unassignedAccounts($devices) ?? [],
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
}
