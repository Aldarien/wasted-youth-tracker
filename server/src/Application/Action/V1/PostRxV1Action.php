<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * POST /v1/rx, see docs/api/v1.md section 4.3.
 */
class PostRxV1Action
{
    public function __construct(private readonly RxService $rxService, private readonly Clock $clock)
    {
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

        // Interim child rule (until P1-6 account mapping): the child is the device's
        // default_user_id, chosen when the parent added the device. account.sid and account.name
        // are validated but not used. A device without a default child is "unassigned": no limits,
        // nothing recorded.
        $serverTime = $this->clock->now()->getTimestamp();
        $userId = $this->device($request)->defaultUserId;
        if ($userId === null) {
            $payload = RxV1Response::unassigned($serverTime, count($parsed->titles));
        } else {
            $result = $this->rxService->process($userId, $parsed->lastError, $parsed->titles, $parsed->hostnames);
            $payload = RxV1Response::toArray($result, $serverTime, count($parsed->titles));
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
