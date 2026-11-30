<?php

namespace Zieren\WYT\Tests\Integration;

final class LoginFlowTest extends WebTestCase
{
    public function testLoginPageRenders(): void
    {
        $this->createParent();
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/login');

        $this->assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        $this->assertStringContainsString('name="username"', $html);
        $this->assertStringContainsString('name="password"', $html);
    }

    public function testValidLoginSignsInAndRedirectsHome(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp();

        $response = $this->request($app, 'POST', '/login', [
            'username' => 'mum',
            'password' => 'correct-horse-battery',
        ]);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $this->assertSame($parent->id, $this->session->parentId());
        $this->assertSame(1, $this->session->regenerations);
    }

    public function testBadPasswordAndUnknownUserGetTheSameGenericResponse(): void
    {
        $this->createParent();
        $app = $this->buildApp();

        $wrongPassword = $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'nope']);
        $unknownUser = $this->request($app, 'POST', '/login', ['username' => 'mum2', 'password' => 'nope']);

        $this->assertSame(401, $wrongPassword->getStatusCode());
        $this->assertSame(401, $unknownUser->getStatusCode());
        $this->assertStringContainsString('Invalid username or password.', (string) $wrongPassword->getBody());
        $this->assertStringContainsString('Invalid username or password.', (string) $unknownUser->getBody());
        $this->assertNull($this->session->parentId());
    }

    public function testMissingFieldsAreRejectedGenerically(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'POST', '/login', ['username' => '']);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testLogoutClearsSessionAndRedirectsToLogin(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp();
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'POST', '/logout');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $this->assertNull($this->session->parentId());
    }

    public function testSignedInParentVisitingLoginIsSentHome(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp();
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'GET', '/login');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
    }
}
