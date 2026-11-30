<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Infrastructure\Http\SecurityHeadersMiddleware;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    private function handle(SecurityHeadersMiddleware $middleware, ServerRequestInterface $request): ResponseInterface
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        return $middleware->process($request, $handler);
    }

    public function testAlwaysSendsBaselineHeaders(): void
    {
        $response = $this->handle(new SecurityHeadersMiddleware(), new ServerRequest('GET', 'http://wyt.test/'));

        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    public function testNoHstsByDefault(): void
    {
        $response = $this->handle(new SecurityHeadersMiddleware(), new ServerRequest('GET', 'https://wyt.test/'));

        $this->assertFalse($response->hasHeader('Strict-Transport-Security'));
    }

    public function testHstsSentOnHttpsWhenForced(): void
    {
        $response = $this->handle(new SecurityHeadersMiddleware(true), new ServerRequest('GET', 'https://wyt.test/'));

        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $response->getHeaderLine('Strict-Transport-Security')
        );
    }

    public function testHstsSentBehindTlsTerminatingProxy(): void
    {
        $request = (new ServerRequest('GET', 'http://wyt.test/'))->withHeader('X-Forwarded-Proto', 'https');

        $response = $this->handle(new SecurityHeadersMiddleware(true), $request);

        $this->assertTrue($response->hasHeader('Strict-Transport-Security'));
    }

    public function testNoHstsOnPlainHttpEvenWhenForced(): void
    {
        $response = $this->handle(new SecurityHeadersMiddleware(true), new ServerRequest('GET', 'http://wyt.test/'));

        $this->assertFalse($response->hasHeader('Strict-Transport-Security'));
    }

    public function testForwardedProtoUsesFirstValue(): void
    {
        $request = (new ServerRequest('GET', 'http://wyt.test/'))->withHeader('X-Forwarded-Proto', 'http, https');

        $this->assertFalse(SecurityHeadersMiddleware::isSecure($request));
    }
}
