<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;

/** The one way the parent API answers with data. */
final class JsonResponse
{
    /** @param array<string, mixed> $data */
    public static function ok(ResponseInterface $response, array $data): ResponseInterface
    {
        // Window titles are cut by bytes in the database, so invalid UTF-8 is replaced, not fatal.
        $response->getBody()->write(json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(200);
    }
}
