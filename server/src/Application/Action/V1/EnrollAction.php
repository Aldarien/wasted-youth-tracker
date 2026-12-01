<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\EnrollDeviceService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Exception\DeviceKeyAlreadyEnrolledException;
use Zieren\WYT\Domain\Exception\EnrollmentTokenException;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Infrastructure\Http\SignedRequestFactory;

/**
 * POST /v1/enroll, see docs/api/v1.md section 4.1. Authenticated by the one-time token and by
 * a signature made with the new key (proof of possession); there is no device id yet.
 */
class EnrollAction
{
    private const MAX_BODY_BYTES = 262144;
    private const MAX_NAME_LENGTH = 100;

    public function __construct(
        private readonly EnrollDeviceService $enrollment,
        private readonly Clock $clock
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (string) $request->getBody();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return ApiError::response($response, 413, 'payload_too_large', 'Request body exceeds 256 KiB.');
        }

        $data = json_decode($body, true);
        $errors = [];
        $token = is_array($data) ? ($data['token'] ?? null) : null;
        $publicKey = is_array($data) ? ($data['public_key'] ?? null) : null;
        $name = is_array($data) ? ($data['device_name'] ?? null) : null;
        $version = is_array($data) ? ($data['client_version'] ?? null) : null;
        if (!is_string($token) || trim($token) === '') {
            $errors[] = 'token';
        }
        $rawKey = is_string($publicKey) ? Base64Url::decode($publicKey) : null;
        if ($rawKey === null || strlen($rawKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            $errors[] = 'public_key';
        }
        if ($name !== null && (!is_string($name) || mb_strlen($name) > self::MAX_NAME_LENGTH)) {
            $errors[] = 'device_name';
        }
        if ($version !== null && !is_string($version)) {
            $errors[] = 'client_version';
        }
        if ($errors || !is_string($token) || !is_string($publicKey) || $rawKey === null) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Request body is invalid.',
                ['fields' => $errors ?: ['$']]
            );
        }

        try {
            $signed = SignedRequestFactory::fromRequest($request);
            $deviceId = $this->enrollment->enroll(
                $signed,
                $token,
                $rawKey,
                $publicKey,
                is_string($name) ? trim($name) : null
            );
        } catch (SignatureException $exception) {
            return ApiError::fromSignature($response, $exception);
        } catch (EnrollmentTokenException $exception) {
            return ApiError::response($response, 403, $exception->errorCode, $exception->getMessage());
        } catch (DeviceKeyAlreadyEnrolledException) {
            return ApiError::response($response, 409, 'key_already_enrolled', 'This public key is already enrolled.');
        }

        $response->getBody()->write(json_encode(
            ['device_id' => $deviceId, 'server_time' => $this->clock->now()->getTimestamp()],
            JSON_THROW_ON_ERROR
        ));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(201);
    }
}
