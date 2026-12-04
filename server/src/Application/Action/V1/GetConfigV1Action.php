<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientUpdateService;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Application\Service\DeviceConfigService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * GET /v1/config, see docs/api/v1.md section 4.2.
 */
class GetConfigV1Action
{
    public function __construct(
        private readonly DeviceConfigService $deviceConfig,
        private readonly Clock $clock,
        private readonly DeviceAccountService $accounts,
        private readonly ClientUpdateService $updates
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $sid = $request->getQueryParams()['sid'] ?? '';
        if (!is_string($sid) || trim($sid) === '' || strlen(trim($sid)) > RxV1Request::MAX_SID_BYTES) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Query parameter sid is required.',
                ['fields' => ['sid']]
            );
        }

        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('GET /v1/config must run behind DeviceAuthMiddleware.');
        }
        // The child comes from (device, SID). The name is not sent here, so a blank one leaves
        // the stored display name alone.
        $account = $this->accounts->resolve($device, trim($sid), '');
        $config = $this->deviceConfig->forAccount($account);
        $payload = ['server_time' => $this->clock->now()->getTimestamp()] + $config
            + ['settings_version' => DeviceConfigService::version($config)];
        // Here as well as in /v1/rx: an account that is not tracked reports only once, but fetches
        // its configuration for as long as it is signed in (docs/api/v1.md section 4.6). Not part
        // of the settings, so not part of their version.
        $running = trim($request->getHeaderLine(DeviceAuthMiddleware::HEADER_VERSION));
        $update = $this->updates->approvedPackage($device, $running === '' ? null : $running);
        if ($update !== null) {
            $payload['update'] = ['version' => $update->version, 'size' => $update->size, 'sha256' => $update->sha256];
        }
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
