<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Application\Service\ParentTokenService;

/**
 * Authenticates a parent API request by `Authorization: Bearer <access token>`. The session and its
 * cookie are never consulted, so no CSRF check is needed. On success the token is exposed as a
 * request attribute and named in the audit trail.
 */
final class RequireParentToken implements MiddlewareInterface
{
    public const TOKEN_ATTRIBUTE = 'parentToken';
    /** Every parent API path starts with this, whatever its version. */
    public const PATH_PREFIX = '/api/parent/';

    public function __construct(
        private readonly ParentTokenService $tokens,
        private readonly TokenIdentity $identity
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        $token = preg_match('/^Bearer\s+(\S+)$/i', $header, $match) === 1
            ? $this->tokens->authenticate($match[1])
            : null;
        if ($token === null) {
            // One answer for every cause, so a caller learns nothing about a token it cannot use.
            return ApiError::response(new Response(), 401, 'unauthorized', 'A valid access token is required.')
                ->withHeader('WWW-Authenticate', 'Bearer realm="parent-api"')
                ->withHeader('Cache-Control', 'no-store');
        }
        $this->identity->set($token);
        return $handler->handle($request->withAttribute(self::TOKEN_ATTRIBUTE, $token));
    }
}
