<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /api/parent/v1/activities: the activities, their patterns and limits. */
final class GetActivitiesAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return JsonResponse::ok($response, $this->api->activities());
    }
}
