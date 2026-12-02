<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Infrastructure\Http\HttpsRedirectMiddleware;

final class HttpsRedirectMiddlewareTest extends TestCase
{
    private function handle(bool $force, ServerRequestInterface $request): ResponseInterface
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        return (new HttpsRedirectMiddleware($force))->process($request, $handler);
    }

    public function testDisabledPassesThrough(): void
    {
        $response = $this->handle(false, new ServerRequest('GET', 'http://wyt.test/'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testHttpIsRedirectedToHttpsKeepingPathAndQuery(): void
    {
        $response = $this->handle(true, new ServerRequest('GET', 'http://wyt.test:8081/rules?tab=1'));

        $this->assertSame(308, $response->getStatusCode());
        $this->assertSame('https://wyt.test/rules?tab=1', $response->getHeaderLine('Location'));
    }

    public function testPostIsRedirectedWith308ToPreserveMethod(): void
    {
        $response = $this->handle(true, new ServerRequest('POST', 'http://wyt.test/rx'));

        $this->assertSame(308, $response->getStatusCode());
    }

    public function testHttpsPassesThrough(): void
    {
        $response = $this->handle(true, new ServerRequest('GET', 'https://wyt.test/'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testForwardedHttpsPassesThrough(): void
    {
        $request = (new ServerRequest('GET', 'http://wyt.test/'))->withHeader('X-Forwarded-Proto', 'https');

        $this->assertSame(200, $this->handle(true, $request)->getStatusCode());
    }

    public function testForwardedHttpIsRedirected(): void
    {
        $request = (new ServerRequest('GET', 'http://wyt.test/'))->withHeader('X-Forwarded-Proto', 'http');

        $this->assertSame(308, $this->handle(true, $request)->getStatusCode());
    }

    public function testHealthAndReadyAreExempt(): void
    {
        $this->assertSame(200, $this->handle(true, new ServerRequest('GET', 'http://wyt.test/health'))->getStatusCode());
        $this->assertSame(200, $this->handle(true, new ServerRequest('GET', 'http://wyt.test/ready'))->getStatusCode());
    }
}
