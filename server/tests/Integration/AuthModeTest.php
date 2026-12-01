<?php

namespace Zieren\WYT\Tests\Integration;

use RuntimeException;

final class AuthModeTest extends WebTestCase
{
    public function testProxyModeKeepsAdminPageOpenWithoutLogin(): void
    {
        $app = $this->buildApp('proxy');

        $response = $this->request($app, 'GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('action="/logout"', (string) $response->getBody());
    }

    public function testProxyModeAcceptsAdminPostWithoutLogin(): void
    {
        $app = $this->buildApp('proxy');

        $response = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $this->assertNotSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    public function testProxyModeHasNoAuthRoutes(): void
    {
        $app = $this->buildApp('proxy');

        foreach ([['GET', '/login'], ['POST', '/login'], ['POST', '/logout'], ['GET', '/setup'], ['POST', '/setup']] as [$method, $path]) {
            try {
                $response = $this->request($app, $method, $path);
                $status = $response->getStatusCode();
            } catch (\Slim\Exception\HttpException $exception) {
                $status = $exception->getCode();
            }
            $this->assertSame(404, $status, "$method $path must not exist in proxy mode");
        }
    }

    public function testSessionModeShowsLogoutLinkToSignedInParent(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('action="/logout"', (string) $response->getBody());
    }

    public function testSessionModeBlocksAnonymousAdminAccess(): void
    {
        $app = $this->buildApp('session');

        $response = $this->request($app, 'GET', '/');

        $this->assertSame(303, $response->getStatusCode());
    }

    public function testAuthModeDefaultsToProxyWhenUnset(): void
    {
        $_ENV['AUTH_MODE'] = '';
        putenv('AUTH_MODE');
        unset($_ENV['AUTH_MODE']);
        $bootstrap = dirname(__DIR__, 2) . '/bootstrap';
        $app = \Zieren\WYT\Infrastructure\Http\App::create($bootstrap);
        (require $bootstrap . '/routes.php')($app);

        $response = $app->handle(new \Nyholm\Psr7\ServerRequest('GET', '/'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUnknownAuthModeIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUTH_MODE');

        $this->buildApp('banana');
    }
}
