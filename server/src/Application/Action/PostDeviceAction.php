<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Command\AddDeviceCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\EnrollmentTokenService;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;

/**
 * POST /devices: the "Add device" form. Renders the enrollment token directly in the response
 * (no redirect, nothing stored), so it is shown exactly once and a reload only re-posts the form.
 */
final class PostDeviceAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly CommandBus $commandBus,
        private readonly IssuedEnrollmentTokens $issued,
        private readonly ?ClientPackageService $packages = null
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $name = is_string($body['deviceName'] ?? null) ? $body['deviceName'] : '';
        $child = is_string($body['userId'] ?? null) ? $body['userId'] : null;

        try {
            $this->commandBus->dispatch(new AddDeviceCommand($name, $child));
        } catch (InvalidArgumentException $exception) {
            return $response->withStatus(400)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withBody(\Nyholm\Psr7\Stream::create($exception->getMessage()));
        }

        $issued = $this->issued->take();
        if ($issued === null) {
            return $response->withStatus(500);
        }
        $uri = $request->getUri();
        $page = $this->view->render($response, 'device-added.twig', [
            'token' => $issued['token'],
            'deviceId' => $issued['deviceId'],
            'deviceName' => trim($name),
            'child' => $child !== null && trim($child) !== '' ? trim($child) : null,
            'serverUrl' => $uri->getScheme() . '://' . $uri->getAuthority(),
            'msiFile' => $this->packages?->latest(ClientPackageService::KIND_MSI)->fileName ?? 'wasted-youth-tracker-X.Y.Z.msi',
            'ttlHours' => intdiv(EnrollmentTokenService::TTL_SECONDS, 3600),
        ]);
        return $page
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }
}
