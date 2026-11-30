<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Domain\Clock;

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

        // TODO(P1-5): resolve the child from (device, SID) and use their overrides. Until the
        // mapping exists the device-level (global) values are returned.
        $client = $this->clientConfigService->getClientSettings();
        $payload = [
            'server_time' => $this->clock->now()->getTimestamp(),
            'account' => ['status' => 'mapped'],
            'settings' => $client['settings'],
            'ignore_processes' => $client['ignore_processes'],
            'watch_processes' => $client['watch_processes'],
        ];
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
