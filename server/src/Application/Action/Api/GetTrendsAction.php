<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /api/parent/v1/trends?days=N: time per child and day over the last N days. */
final class GetTrendsAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $days = $request->getQueryParams()['days'] ?? null;
        return JsonResponse::ok($response, $this->api->trends(is_string($days) ? (int) $days : null));
    }
}
