<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;

/**
 * Builds the v1 error body described in docs/api/v1.md section 6.
 */
final class ApiError
{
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
        $response->getBody()->write(json_encode(['error' => $error], JSON_THROW_ON_ERROR));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }
}
