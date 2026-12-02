<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\TimeRequestService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * POST /v1/time-request, see docs/api/v1.md section 4.5. Signed by the device; the child asks for
 * more time. Body: `{"account": {"sid": "...", "name": "..."}}`. Answers `{"status": ...}`.
 */
class PostTimeRequestV1Action
{
    private const MAX_BODY_BYTES = 4096;

    public function __construct(private readonly TimeRequestService $requests)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device || $device->id === null) {
            return ApiError::response($response, 401, 'unknown_device', 'Unknown device.');
        }
        $body = (string) $request->getBody();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return ApiError::response($response, 413, 'payload_too_large', 'Request body is too large.');
        }
        $data = json_decode($body, true);
        $account = is_array($data) && is_array($data['account'] ?? null) ? $data['account'] : [];
        $sid = $account['sid'] ?? null;
        $name = $account['name'] ?? '';
        if (!is_string($sid) || trim($sid) === '' || !is_string($name)) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Request body is invalid.',
                ['fields' => ['account']]
            );
        }
        $status = $this->requests->request($device, $sid, $name);
        $response->getBody()->write(json_encode(['status' => $status], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(200);
    }
}
