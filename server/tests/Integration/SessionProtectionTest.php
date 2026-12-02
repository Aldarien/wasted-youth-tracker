<?php

namespace Zieren\WYT\Tests\Integration;

final class SessionProtectionTest extends WebTestCase
{
    public function testAnonymousAdminPageRedirectsToLogin(): void
    {
        $app = $this->buildApp('session');

        $get = $this->request($app, 'GET', '/');
        $post = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        foreach ([$get, $post] as $response) {
            $this->assertSame(303, $response->getStatusCode());
            $this->assertSame('/login', $response->getHeaderLine('Location'));
        }
        $this->assertSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    public function testSignedInParentSeesAdminPage(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'GET', '/');

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSignedInParentCanPost(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $this->assertNotSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function exemptRoutes(): array
    {
        return [
            'health' => ['GET', '/health'],
            'ready' => ['GET', '/ready'],
            'legacy config' => ['GET', '/config'],
            'legacy rx' => ['POST', '/rx'],
            'v1 config' => ['GET', '/v1/config'],
            'v1 rx' => ['POST', '/v1/rx'],
            'v1 enroll' => ['POST', '/v1/enroll'],
            'login page' => ['GET', '/login'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exemptRoutes')]
    public function testClientAndHealthRoutesAreNotRedirectedToLogin(string $method, string $path): void
    {
        $this->createParent();
        $app = $this->buildApp('session');

        $response = $this->request($app, $method, $path, null, false);

        $this->assertNotSame(403, $response->getStatusCode(), "$method $path must stay exempt from CSRF");
        $this->assertNotSame('/login', $response->getHeaderLine('Location'), "$method $path must stay exempt");
        $this->assertNotSame(303, $response->getStatusCode());
    }
}
