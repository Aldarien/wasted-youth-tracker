<?php

namespace Zieren\WYT\Application\Action\Api;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /api/parent/v1/patterns/preview?mode=&words=&whole= or ?regex=: what a pattern would catch. */
final class GetPatternPreviewAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $preview = $this->api->patternPreview($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return ApiError::response($response, 400, 'invalid_request', $e->getMessage());
        }
        return JsonResponse::ok($response, $preview);
    }
}
