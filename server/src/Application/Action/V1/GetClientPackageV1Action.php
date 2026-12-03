<?php

namespace Zieren\WYT\Application\Action\V1;

use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\ClientUpdateService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/** GET /v1/client-package: the installer a parent approved for this PC (docs/api/v1.md 4.6). */
final class GetClientPackageV1Action
{
    public function __construct(
        private readonly ClientPackageService $packages,
        private readonly ClientUpdateService $updates
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('GET /v1/client-package must run behind DeviceAuthMiddleware.');
        }
        $running = trim($request->getHeaderLine(DeviceAuthMiddleware::HEADER_VERSION));
        $package = $this->updates->approvedPackage($device, $running === '' ? null : $running);
        $handle = $package === null ? null : $this->packages->open($package);
        if ($package === null || $handle === null) {
            return ApiError::response($response, 404, 'no_update', 'No update is approved for this device.');
        }
        return $response
            ->withBody(Stream::create($handle))
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) $package->size)
            ->withHeader('Cache-Control', 'no-store');
    }
}
