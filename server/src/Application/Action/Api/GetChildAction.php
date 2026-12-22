<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /api/parent/v1/children/{id}?history=N: one child; N is the page of the history. */
final class GetChildAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, string $id): ResponseInterface
    {
        $page = $request->getQueryParams()['history'] ?? null;
        $child = $this->api->child($id, is_string($page) ? (int) $page : 1);
        if ($child === null) {
            return ApiError::response($response, 404, 'not_found', 'No such child.');
        }
        return JsonResponse::ok($response, $child);
    }
}
