<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;
use Zieren\WYT\Tests\Support\ArrayParentSession;

final class RequireParentSessionTest extends TestCase
{
    private function handler(?ServerRequestInterface &$seen): RequestHandlerInterface
    {
        return new class ($seen) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$seen)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $request;
                return new Response(200);
            }
        };
    }

    public function testAnonymousRequestIsRedirectedToLogin(): void
    {
        $seen = null;
        $middleware = new RequireParentSession(new ArrayParentSession());

        foreach (['GET', 'POST'] as $method) {
            $response = $middleware->process(new ServerRequest($method, '/'), $this->handler($seen));
            $this->assertSame(303, $response->getStatusCode());
            $this->assertSame('/login', $response->getHeaderLine('Location'));
        }
        $this->assertNull($seen, 'handler must not run for anonymous requests');
    }

    public function testSignedInRequestPassesWithParentIdAttribute(): void
    {
        $seen = null;
        $session = new ArrayParentSession();
        $session->login(5);
        $middleware = new RequireParentSession($session);

        $response = $middleware->process(new ServerRequest('GET', '/'), $this->handler($seen));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($seen);
        $this->assertSame(5, $seen->getAttribute(RequireParentSession::PARENT_ID_ATTRIBUTE));
        $this->assertTrue($session->started);
    }
}
