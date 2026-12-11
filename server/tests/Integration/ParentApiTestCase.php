<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Security\TokenLevel;

/** Token and GET helpers for the parent API read routes. */
abstract class ParentApiTestCase extends WebTestCase
{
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

    /** @return array<string, mixed> the body of a successful answer */
    protected function json(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
