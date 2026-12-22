<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository;

/** The console page where a parent creates, lists and revokes access tokens. */
final class ParentTokensUiTest extends WebTestCase
{
    private const SECRET = '/wyt_pat_[A-Za-z0-9_-]{43}/';

    public function testCreatedTokenIsShownOnceAndOpensTheApi(): void
    {
        $app = $this->signedInApp();

        $response = $this->create($app);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertStringContainsString('class="token-code"', (string) $response->getBody());
        $secret = $this->secretIn($response);
        $this->assertSame(200, $this->callApi($app, $secret)->getStatusCode());

        $list = $this->page($app);
        $this->assertStringContainsString('laptop', $list);
        $this->assertStringContainsString('mum', $list);
        $this->assertStringNotContainsString($secret, $list);
        $this->assertStringNotContainsString(hash('sha256', $secret), $list);
    }

    public function testFormPreselectsReadAndNinetyDays(): void
    {
        $page = $this->page($this->signedInApp());

        $this->assertMatchesRegularExpression('/<option value="read" selected>/', $page);
        $this->assertMatchesRegularExpression('/<option value="90" selected>/', $page);
        $this->assertStringContainsString('See everything, change nothing', $page);
    }

    public function testCreationIsAuditedWithoutTheSecret(): void
    {
        $app = $this->signedInApp();

        $this->create($app);

        $entry = $this->connection->query('SELECT action, subject, detail FROM audit_log')[0];
        $this->assertSame('CreateParentTokenCommand', $entry['action']);
        $this->assertSame('laptop', $entry['subject']);
        $this->assertStringContainsString('"level":"daily"', $entry['detail']);
        $this->assertStringNotContainsString('wyt_pat_', $entry['detail']);
    }

    public function testRevokedTokenStopsWorking(): void
    {
        $app = $this->signedInApp();
        $secret = $this->secretIn($this->create($app));
        $id = (int) $this->connection->query('SELECT id FROM parent_tokens')[0]['id'];
        $this->assertStringContainsString("/tokens/$id/revoke", $this->page($app));

        $response = $this->request($app, 'POST', "/tokens/$id/revoke");

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/tokens', $response->getHeaderLine('Location'));
        $this->assertSame(401, $this->callApi($app, $secret)->getStatusCode());
        $this->assertSame(
            ['CreateParentTokenCommand', 'RevokeParentTokenCommand'],
            array_column($this->connection->query('SELECT action FROM audit_log ORDER BY id'), 'action')
        );
        $page = $this->page($app);
        $this->assertStringContainsString('<td>revoked</td>', $page);
        $this->assertStringNotContainsString("/tokens/$id/revoke", $page);
    }

    public function testRevokeButtonAsksForConfirmationNamingTheToken(): void
    {
        $app = $this->signedInApp();
        $this->create($app, ['tokenName' => "Ana's phone"]);

        $page = $this->page($app);

        $this->assertSame(1, preg_match('/onclick="return confirm\(\'([^\'"]*)\'\)"/', $page, $matches));
        // Twig's js escaping yields \uXXXX and short escapes, which JSON decodes the same way.
        $this->assertSame(
            "Revoke Ana's phone? Anything using this token stops working at once.",
            json_decode('"' . $matches[1] . '"')
        );
    }

    public function testExpiredTokenIsListedWithoutARevokeButton(): void
    {
        $app = $this->signedInApp();
        $other = $this->createParent('dad');
        $token = (new PdoParentTokenRepository($this->connection))->add(
            new ParentToken(null, (int) $other->id, 'old phone', TokenLevel::Read, str_repeat('a', 64), 1, 9000)
        );

        $page = $this->page($app);

        $this->assertStringContainsString('old phone', $page);
        $this->assertStringContainsString('<td>expired</td>', $page);
        $this->assertStringNotContainsString("/tokens/{$token->id}/revoke", $page);
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function badInput(): array
    {
        return [
            'unknown level' => [['tokenLevel' => 'root'], 'Choose a level.'],
            'unknown lifetime' => [['tokenDays' => '7'], 'Choose 30, 90 or 365 days.'],
            'no name' => [['tokenName' => ''], 'Give the token a name.'],
            'name over 64 bytes' => [['tokenName' => str_repeat('á', 33)], 'Use a shorter name.'],
        ];
    }

    /** @param array<string, string> $override */
    #[DataProvider('badInput')]
    public function testBadInputIsRefused(array $override, string $message): void
    {
        $app = $this->signedInApp();

        $response = $this->create($app, $override);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame($message, (string) $response->getBody());
        $this->assertSame([], $this->connection->query('SELECT id FROM parent_tokens'));
    }

    public function testRefusalIsTranslatedForASpanishRequest(): void
    {
        $app = $this->signedInApp();

        $response = $this->request(
            $app,
            'POST',
            '/tokens',
            ['tokenName' => '  ', 'tokenLevel' => 'daily', 'tokenDays' => '30'],
            headers: ['Accept-Language' => 'es']
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Ponle un nombre al token.', (string) $response->getBody());
    }

    public function testNameWithAccentsIsShownAsTyped(): void
    {
        $app = $this->signedInApp();

        $this->create($app, ['tokenName' => 'Mamá']);

        $this->assertStringContainsString('<td class="wrap-cell">Mamá</td>', $this->page($app));
    }

    public function testAnonymousVisitorIsSentToTheLogin(): void
    {
        $this->createParent();
        $app = $this->buildApp();

        foreach ([['GET', '/tokens'], ['POST', '/tokens'], ['POST', '/tokens/1/revoke']] as [$method, $path]) {
            $response = $this->request($app, $method, $path);
            $this->assertSame(303, $response->getStatusCode(), "$method $path");
            $this->assertSame('/login', $response->getHeaderLine('Location'), "$method $path");
        }
        $this->assertSame([], $this->connection->query('SELECT id FROM parent_tokens'));
    }

    public function testPostWithoutCsrfIsRefused(): void
    {
        $app = $this->signedInApp();

        foreach (['/tokens', '/tokens/1/revoke'] as $path) {
            $this->assertSame(403, $this->request($app, 'POST', $path, csrf: false)->getStatusCode(), $path);
        }
    }

    public function testRevokingSomethingThatIsNotANumberIsNotFound(): void
    {
        $app = $this->signedInApp();

        $this->assertSame(404, $this->request($app, 'POST', '/tokens/abc/revoke')->getStatusCode());
    }

    public function testHeaderLinksToThePageInSessionMode(): void
    {
        $app = $this->signedInApp();

        $this->assertStringContainsString('href="/tokens"', (string) $this->request($app, 'GET', '/')->getBody());
    }

    public function testThePageDoesNotExistInProxyMode(): void
    {
        $app = $this->buildApp('proxy');

        foreach ([['GET', '/tokens'], ['POST', '/tokens'], ['POST', '/tokens/1/revoke']] as [$method, $path]) {
            $this->assertSame(404, $this->request($app, $method, $path)->getStatusCode(), "$method $path");
        }
        $home = (string) $this->request($app, 'GET', '/')->getBody();
        $this->assertStringNotContainsString('Access tokens', $home);
        $this->assertStringNotContainsString('href="/tokens"', $home);
    }

    private function signedInApp(): App
    {
        $parent = $this->createParent();
        $app = $this->buildApp();
        $this->session->login((int) $parent->id);
        return $app;
    }

    /** @param array<string, string> $override */
    private function create(App $app, array $override = []): ResponseInterface
    {
        $form = $override + ['tokenName' => 'laptop', 'tokenLevel' => 'daily', 'tokenDays' => '30'];
        return $this->request($app, 'POST', '/tokens', $form);
    }

    private function page(App $app): string
    {
        $response = $this->request($app, 'GET', '/tokens');
        $this->assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }

    private function secretIn(ResponseInterface $response): string
    {
        $this->assertSame(1, preg_match(self::SECRET, (string) $response->getBody(), $matches));
        return $matches[0];
    }

    private function callApi(App $app, string $secret): ResponseInterface
    {
        return $this->request($app, 'GET', '/api/parent/v1/token', headers: ['Authorization' => "Bearer $secret"]);
    }
}
