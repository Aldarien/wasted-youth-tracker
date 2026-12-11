<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Infrastructure\Http\RequireParentToken;

/** GET /api/parent/v1/token: what the access token in use is and may do. */
final class GetTokenAction
{
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $request->getAttribute(RequireParentToken::TOKEN_ATTRIBUTE);
        assert($token instanceof ParentToken);
        $response->getBody()->write(json_encode([
            'name' => $token->name,
            'level' => $token->level->value,
            'expires_at' => $token->expiresAt,
        ], JSON_THROW_ON_ERROR));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(200);
    }
}
