<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /api/parent/v1/patterns/check?regex=: whether a typed pattern can be used. */
final class GetPatternCheckAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $regex = $request->getQueryParams()['regex'] ?? null;
        $reason = $this->api->patternCheck(is_string($regex) ? $regex : '');
        return JsonResponse::ok($response, ['usable' => $reason === null, 'reason' => $reason]);
    }
}
