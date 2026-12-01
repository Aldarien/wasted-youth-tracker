<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * GET /v1/config, see docs/api/v1.md section 4.2.
 */
class GetConfigV1Action
{
    public function __construct(
        private readonly ClientConfigService $clientConfigService,
        private readonly Clock $clock
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $sid = $request->getQueryParams()['sid'] ?? '';
        if (!is_string($sid) || trim($sid) === '') {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Query parameter sid is required.',
                ['fields' => ['sid']]
            );
        }

        // Interim child rule (until P1-6 account mapping): the child is the device's
        // default_user_id, so its per-child overrides apply and the account is "mapped". A device
        // without one is "unassigned" and gets the global (device-level) values.
        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('GET /v1/config must run behind DeviceAuthMiddleware.');
        }
        $client = $this->clientConfigService->getClientSettings($device->defaultUserId);
        $payload = [
            'server_time' => $this->clock->now()->getTimestamp(),
            'account' => ['status' => $device->defaultUserId === null ? 'unassigned' : 'mapped'],
            'settings' => $client['settings'],
            'ignore_processes' => $client['ignore_processes'],
            'watch_processes' => $client['watch_processes'],
        ];
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
