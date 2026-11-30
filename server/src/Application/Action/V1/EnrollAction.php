<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Stub for POST /v1/enroll. Real implementation: P1-5.6.
 */
class EnrollAction
{
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ApiError::response($response, 501, 'not_implemented', 'Device enrollment is not available yet.');
    }
}
