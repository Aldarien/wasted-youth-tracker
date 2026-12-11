<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ParentApiTokenTest extends WebTestCase
{
    private const PATH = '/api/parent/v1/token';

    protected function tearDown(): void
    {
        unset($_ENV['FORCE_HTTPS']);
        putenv('FORCE_HTTPS');
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function schemes(): array
    {
        return ['canonical' => ['Bearer'], 'lower case' => ['bearer']];
    }

    #[DataProvider('schemes')]
    public function testValidTokenDescribesItself(string $scheme): void
    {
        $app = $this->buildApp();
        $secret = $this->issue($app);
        $token = $this->tokens($app)->all()[0];

        $response = $this->get($app, "$scheme $secret");

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(
            ['name' => 'Phone', 'level' => 'daily', 'expires_at' => $token->expiresAt],
            json_decode((string) $response->getBody(), true)
        );
        $this->assertFalse($this->session->started, 'the API must not start a session');
    }

    public function testAuthenticatedTokenIsRecordedForTheAuditTrail(): void
    {
        $app = $this->buildApp();
        $secret = $this->issue($app);

        $this->get($app, "Bearer $secret");

        $container = $app->getContainer();
        $this->assertNotNull($container);
        $this->assertSame('Phone', $container->get(TokenIdentity::class)->get()?->name);
    }

    /** @return array<string, array{0: string|null}> */
    public static function badHeaders(): array
    {
        return [
            'no header' => [null],
            'scheme alone' => ['Bearer'],
            'other scheme' => ['Basic abc'],
            'wrong secret' => ['Bearer ' . ParentTokenService::PREFIX . str_repeat('a', 43)],
            'oversized secret' => ['Bearer ' . str_repeat('x', 5000)],
        ];
    }

    #[DataProvider('badHeaders')]
    public function testBadCredentialsAreRefused(?string $header): void
    {
        $app = $this->buildApp();
        $this->issue($app);

        $this->assertUnauthorized($this->get($app, $header));
    }

    public function testRevokedTokenIsRefused(): void
    {
        $app = $this->buildApp();
        $secret = $this->issue($app);
        $this->tokens($app)->revoke((int) $this->tokens($app)->all()[0]->id);

        $this->assertUnauthorized($this->get($app, "Bearer $secret"));
    }

    public function testSignedInSessionDoesNotOpenTheApi(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp();
        $this->session->login((int) $parent->id);

        $this->assertUnauthorized($this->get($app, null));
        $this->assertFalse($this->session->started, 'the API must not start a session');
    }

    public function testRouteDoesNotExistInProxyMode(): void
    {
        $app = $this->buildApp('proxy');
        $secret = $this->issue($app);

        $response = $this->get($app, "Bearer $secret");

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['code' => 'not_found', 'message' => 'Not found.']],
            json_decode((string) $response->getBody(), true)
        );
    }

    public function testPlainHttpIsRedirectedNotServedWhenHttpsIsForced(): void
    {
        $_ENV['FORCE_HTTPS'] = 'true';
        putenv('FORCE_HTTPS=true');
        $app = $this->buildApp();
        $secret = $this->issue($app);

        $response = $this->request($app, 'GET', 'http://wyt.test' . self::PATH, headers: ['Authorization' => "Bearer $secret"]);

        $this->assertSame(308, $response->getStatusCode());
        $this->assertSame('https://wyt.test' . self::PATH, $response->getHeaderLine('Location'));
        $this->assertSame('', (string) $response->getBody());
        $this->assertNull($this->tokens($app)->all()[0]->lastUsedAt, 'the token must not be accepted over HTTP');
    }

    private function tokens(App $app): ParentTokenService
    {
        $container = $app->getContainer();
        $this->assertNotNull($container);
        return $container->get(ParentTokenService::class);
    }

    private function issue(App $app): string
    {
        $parent = $this->createParent('dad');
        return $this->tokens($app)->issue((int) $parent->id, 'Phone', TokenLevel::Daily, 30);
    }

    private function get(App $app, ?string $authorization): ResponseInterface
    {
        $headers = $authorization === null ? [] : ['Authorization' => $authorization];
        return $this->request($app, 'GET', self::PATH, headers: $headers);
    }

    /** A 401 in the API error shape; never the login redirect of the browser pages. */
    private function assertUnauthorized(ResponseInterface $response): void
    {
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Location'));
        $this->assertSame('Bearer realm="parent-api"', $response->getHeaderLine('WWW-Authenticate'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            ['error' => ['code' => 'unauthorized', 'message' => 'A valid access token is required.']],
            json_decode((string) $response->getBody(), true)
        );
    }
}
