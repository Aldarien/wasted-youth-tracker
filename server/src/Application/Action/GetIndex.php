<?php
namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\Service\ClientConfigService;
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
        private readonly ?AuditLogQuery $auditLog = null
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
            ]
        ));
    }
}
