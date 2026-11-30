<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Redirects plain HTTP requests to HTTPS when FORCE_HTTPS is enabled.
 *
 * Uses 308 so the method and body of POST requests are preserved. Health and readiness
 * probes are exempt because orchestrators usually call them over plain HTTP inside the network.
 */
final class HttpsRedirectMiddleware implements MiddlewareInterface
{
    private const EXEMPT_PATHS = ['/health', '/ready'];

    public function __construct(
        private readonly bool $forceHttps
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        if (!$this->forceHttps
            || SecurityHeadersMiddleware::isSecure($request)
            || in_array($request->getUri()->getPath(), self::EXEMPT_PATHS, true)
        ) {
            return $handler->handle($request);
        }

        $uri = $request->getUri()->withScheme('https')->withPort(null);
        return new Response(308, ['Location' => (string) $uri]);
    }
}
