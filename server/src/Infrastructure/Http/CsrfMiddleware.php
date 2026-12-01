<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Application\Service\CsrfTokenService;

/**
 * CSRF protection for the browser UI routes (POST /, /login, /logout, /setup).
 *
 * The rule, identical in AUTH_MODE=session and proxy: the PHP session is opened on every request
 * that passes through this middleware (so the form page gets a token), and every state-changing
 * method must present that session's token in the `_csrf` form field or the X-CSRF-Token header.
 * A missing or wrong token answers 403 before the action runs. It is never attached to /rx,
 * /config, /v1/*, /health or /ready.
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private readonly ParentSessionInterface $session,
        private readonly CsrfTokenService $tokens
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start($request);
        if (in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        $body = $request->getParsedBody();
        $candidate = is_array($body) ? ($body[CsrfTokenService::FIELD_NAME] ?? null) : null;
        if ($candidate === null) {
            $candidate = $request->getHeaderLine(CsrfTokenService::HEADER_NAME);
        }
        if (!$this->tokens->isValid($candidate)) {
            $response = new Response(403, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
            $response->getBody()->write('Invalid or missing CSRF token. Reload the page and try again.');
            return $response;
        }
        return $handler->handle($request);
    }
}
