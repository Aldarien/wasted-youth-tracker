<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /v1/rx, see docs/api/v1.md section 4.3. Parsing and validation here (P2-2.1); the
 * service call and JSON response follow in P2-2.2 / P2-2.3.
 */
class PostRxV1Action
{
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

        return ApiError::response($response, 501, 'not_implemented', 'Not wired yet.');
    }
}
