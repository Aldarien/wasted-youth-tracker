<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Infrastructure\Http\RequireParentToken;

/** GET /api/parent/v1/actions: the actions this token may run, with their fields. */
final class GetActionsAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $request->getAttribute(RequireParentToken::TOKEN_ATTRIBUTE);
        assert($token instanceof ParentToken);
        return JsonResponse::ok($response, ['actions' => $this->api->actions(Caller::token($token->level))]);
    }
}
