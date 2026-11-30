<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Clock;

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

        // TODO(P1-5): resolve the child from (device, account SID) once device auth exists.
        // Until then the Windows account name is the legacy user id.
        $result = $this->rxService->process(
            $parsed->accountName,
            $parsed->lastError,
            $parsed->titles,
            $parsed->hostnames
        );

        $payload = RxV1Response::toArray(
            $result,
            $this->clock->now()->getTimestamp(),
            count($parsed->titles)
        );
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
