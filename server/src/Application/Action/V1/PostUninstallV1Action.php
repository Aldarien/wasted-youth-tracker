<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\UninstallCodeService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Exception\UninstallCodeException;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * POST /v1/uninstall, see docs/api/v1.md section 4.4. Signed by the device; redeems the code a
 * parent issued for exactly this device and revokes it. Nothing about the code is echoed.
 */
class PostUninstallV1Action
{
    private const MAX_BODY_BYTES = 4096;

    public function __construct(private readonly UninstallCodeService $codes)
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
        $code = is_array($data) ? ($data['code'] ?? null) : null;
        if (!is_string($code) || trim($code) === '') {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Request body is invalid.',
                ['fields' => ['code']]
            );
        }

        try {
            $this->codes->redeem($device->id, $code);
        } catch (UninstallCodeException $exception) {
            return ApiError::response($response, 403, $exception->errorCode, $exception->getMessage());
        }

        $response->getBody()->write(json_encode(['ok' => true], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(200);
    }
}
