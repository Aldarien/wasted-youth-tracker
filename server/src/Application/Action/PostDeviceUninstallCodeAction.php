<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\IssueUninstallCodeCommand;
use Zieren\WYT\Application\Service\IssuedUninstallCodes;
use Zieren\WYT\Application\Service\UninstallCodeService;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/**
 * POST /devices/{id}/uninstall-code: renders the one-time code directly in the response (nothing
 * stored in the session, no redirect), so it is shown once and a reload only asks again.
 */
final class PostDeviceUninstallCodeAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly CommandBus $commandBus,
        private readonly IssuedUninstallCodes $issued,
        private readonly DeviceRepositoryInterface $devices
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $id = RouteContext::fromRequest($request)->getRoute()?->getArgument('id');
        if (!is_string($id) || preg_match('/^[0-9]{1,10}$/', $id) !== 1) {
            return $response->withStatus(404);
        }
        $deviceId = (int) $id;

        try {
            $this->commandBus->dispatch(new IssueUninstallCodeCommand($deviceId));
        } catch (InvalidArgumentException $exception) {
            return $response->withStatus(400)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withBody(Stream::create($exception->getMessage()));
        }

        $issued = $this->issued->take();
        if ($issued === null) {
            return $response->withStatus(500);
        }
        $page = $this->view->render($response, 'device-uninstall-code.twig', [
            'code' => $issued['code'],
            'deviceName' => $this->devices->findById($deviceId)?->name ?: '(unnamed device)',
            'ttlMinutes' => intdiv(UninstallCodeService::TTL_SECONDS, 60),
        ]);
        return $page
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }
}
