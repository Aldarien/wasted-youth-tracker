<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;

/**
 * Builds the v1 error body described in docs/api/v1.md section 6.
 */
final class ApiError
{
    /** 401 for a failed signature check; timestamp errors carry the server time (section 3.3). */
    public static function fromSignature(
        ResponseInterface $response,
        \Zieren\WYT\Domain\Security\SignatureException $exception
    ): ResponseInterface {
        return self::response(
            $response,
            401,
            $exception->errorCode,
            $exception->getMessage(),
            $exception->serverTime !== null ? ['server_time' => $exception->serverTime] : null
        );
    }

    /**
     * @param array<string, mixed>|null $details
     */
    public static function response(
        ResponseInterface $response,
        int $status,
        string $code,
        string $message,
        ?array $details = null
    ): ResponseInterface {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) {
            $error['details'] = $details;
        }
        // A message can quote what the caller sent, which need not be valid UTF-8.
        $response->getBody()->write(json_encode(['error' => $error], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }
}
