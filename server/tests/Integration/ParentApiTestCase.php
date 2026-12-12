<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

/** An app with a read token, and what the tests of the parent API read routes do with them. */
abstract class ParentApiTestCase extends WebTestCase
{
    protected App $app;
    protected string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp();
        $this->secret = $this->token($this->app);
    }

    protected function token(App $app, TokenLevel $level = TokenLevel::Read): string
    {
        $parent = $this->createParent('api-' . bin2hex(random_bytes(4)));
        $container = $app->getContainer();
        $this->assertNotNull($container);
        return $container->get(ParentTokenService::class)->issue((int) $parent->id, 'Phone', $level, 30);
    }

    /** @param string $path below /api/parent/v1, with its query string if any */
    protected function apiGet(App $app, string $path, string $secret): ResponseInterface
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $request = new ServerRequest('GET', '/api/parent/v1' . $path, ['Authorization' => "Bearer $secret"]);
        return $app->handle($request->withQueryParams($query));
    }

    /**
     * A POST the way a client sends it: the JSON text as body. The body parsing middleware reads it,
     * the test does not parse it for the app. An empty array is sent as the empty object {}.
     *
     * @param array<array-key, mixed> $body
     */
    protected function apiPost(App $app, string $path, string $secret, array $body): ResponseInterface
    {
        return $this->apiPostRaw($app, $path, $secret, json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR), 'application/json');
    }

    /** A POST with exactly this body text and content type (none when null). */
    protected function apiPostRaw(App $app, string $path, string $secret, string $body, ?string $contentType): ResponseInterface
    {
        $headers = ['Authorization' => "Bearer $secret"];
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }
        return $app->handle(new ServerRequest('POST', '/api/parent/v1' . $path, $headers, $body));
    }

    /** @return array<string, mixed> the body of a successful answer */
    protected function json(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> the data of a route, asked with this test's token */
    protected function get(string $path): array
    {
        return $this->json($this->apiGet($this->app, $path, $this->secret));
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        return $container->get($id);
    }

    protected function override(string $id, mixed $value): void
    {
        $container = $this->app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set($id, $value);
    }

    /** Fixes the app's time at today's noon, so "today" cannot change under a test. */
    protected function freezeAtNoon(): DateTimeImmutable
    {
        $noon = new DateTimeImmutable('today 12:00');
        $this->override(Clock::class, new FrozenClock($noon));
        return $noon;
    }

    protected function addChild(string $id): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser($id);
    }
}
