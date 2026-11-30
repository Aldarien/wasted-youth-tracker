<?php

namespace Zieren\WYT\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    private const HSTS = 'max-age=31536000; includeSubDomains';

    /**
     * @param bool $forceHttps When true, send HSTS on HTTPS responses.
     */
    public function __construct(
        private readonly bool $forceHttps = false
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $response = $handler->handle($request)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // HSTS is only meaningful (and only honored by browsers) on secure responses.
        if ($this->forceHttps && self::isSecure($request)) {
            $response = $response->withHeader('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }

    /**
     * True when the request reached us over HTTPS, either directly or through a
     * TLS-terminating reverse proxy that sets X-Forwarded-Proto.
     */
    public static function isSecure(ServerRequestInterface $request): bool
    {
        if (strtolower($request->getUri()->getScheme()) === 'https') {
            return true;
        }
        $forwarded = $request->getHeaderLine('X-Forwarded-Proto');
        if ($forwarded !== '') {
            $first = strtolower(trim(explode(',', $forwarded)[0]));
            return $first === 'https';
        }
        return false;
    }
}
