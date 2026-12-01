<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

final class CsrfProtectionTest extends WebTestCase
{
    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['session' => ['session'], 'proxy' => ['proxy']];
    }

    #[DataProvider('modes')]
    public function testPostWithoutTokenIsForbidden(string $mode): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp($mode);
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid'], false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    #[DataProvider('modes')]
    public function testPostWithWrongTokenIsForbidden(string $mode): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp($mode);
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid', '_csrf' => 'forged'], false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    #[DataProvider('modes')]
    public function testPostWithSessionTokenIsAccepted(string $mode): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp($mode);
        $this->session->login((int) $parent->id);

        $response = $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertNotSame([], $this->connection->query("SELECT id FROM users WHERE id = 'kid'"));
    }

    public function testRenderedPageCarriesTheSessionToken(): void
    {
        $this->createParent();
        $app = $this->buildApp('proxy');

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString(
            'name="_csrf" value="' . $this->session->csrfToken() . '"',
            $html
        );
    }

    public function testLoginAndLogoutRejectMissingToken(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');

        $login = $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'correct-horse-battery'], false);
        $this->assertSame(403, $login->getStatusCode());
        $this->assertNull($this->session->parentId());

        $this->session->login((int) $parent->id);
        $logout = $this->request($app, 'POST', '/logout', null, false);
        $this->assertSame(403, $logout->getStatusCode());
        $this->assertSame((int) $parent->id, $this->session->parentId());
    }

    public function testSetupRejectsMissingToken(): void
    {
        $app = $this->buildApp('session');

        $response = $this->request($app, 'POST', '/setup', [
            'username' => 'mum', 'password' => 'correct-horse-battery', 'passwordConfirm' => 'correct-horse-battery',
        ], false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->connection->query('SELECT id FROM parents'));
    }

    public function testClientEndpointsStayExemptInBothModes(): void
    {
        foreach (['session', 'proxy'] as $mode) {
            $app = $this->buildApp($mode);
            foreach ([['POST', '/rx'], ['POST', '/v1/rx'], ['POST', '/v1/enroll'], ['GET', '/config'], ['GET', '/health']] as [$m, $p]) {
                $response = $this->request($app, $m, $p, null, false);
                $this->assertNotSame(403, $response->getStatusCode(), "$mode $m $p must not require CSRF");
            }
        }
    }
}
