<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * POST /v1/rx, see docs/api/v1.md section 4.3.
 */
class PostRxV1Action
{
    public function __construct(
        private readonly RxService $rxService,
        private readonly Clock $clock,
        private readonly DeviceAccountService $accounts
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (string) $request->getBody();
        if (strlen($body) > RxV1Request::MAX_BODY_BYTES) {
            return ApiError::response($response, 413, 'payload_too_large', 'Request body exceeds 256 KiB.');
        }

        $parsed = RxV1Request::parse($body);
        if (is_array($parsed)) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Request body is invalid.',
                ['fields' => $parsed]
            );
        }

        // The child comes from (authenticated device, reported SID) via the parent-edited account
        // mapping. Tracked: recorded for that child. Untracked and unassigned: nothing recorded and
        // no limits (an unassigned account is waiting for a parent, see DeviceAccountService).
        $serverTime = $this->clock->now()->getTimestamp();
        $account = $this->accounts->resolve($this->device($request), $parsed->sid, $parsed->accountName);
        if ($account->isTracked() && $account->userId !== null) {
            $result = $this->rxService->process(
                $account->userId,
                $parsed->lastError,
                $parsed->titles,
                $parsed->hostnames
            );
            $payload = RxV1Response::toArray($result, $serverTime, count($parsed->titles));
        } else {
            $payload = RxV1Response::withoutChild(
                $account->isUntracked() ? 'untracked' : 'unassigned',
                $serverTime,
                count($parsed->titles)
            );
        }
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function device(ServerRequestInterface $request): Device
    {
        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('POST /v1/rx must run behind DeviceAuthMiddleware.');
        }
        return $device;
    }
}
