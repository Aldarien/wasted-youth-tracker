<?php

namespace Zieren\WYT\Tests\Integration;

/** Unmatched routes and wrong methods are answered by the app itself, not by the 500 fallback. */
final class HttpErrorResponseTest extends WebTestCase
{
    public function testUnknownPageIsAPlainTextNotFound(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/no/such/page');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Not found.', (string) $response->getBody());
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
    }

    public function testWrongMethodOnAPageNamesTheAllowedOnes(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'DELETE', '/health');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->getHeaderLine('Allow'));
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    public function testUnknownParentApiPathIsAJsonNotFound(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/api/parent/v1/nothing');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            ['error' => ['code' => 'not_found', 'message' => 'Not found.']],
            json_decode((string) $response->getBody(), true)
        );
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(
            [['route_group' => 'parent_api', 'status_class' => '4xx']],
            $this->connection->query('SELECT route_group, status_class FROM metrics_http')
        );
    }

    public function testUnknownClientApiPathIsAJsonNotFound(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/v1/nothing');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            ['error' => ['code' => 'not_found', 'message' => 'Not found.']],
            json_decode((string) $response->getBody(), true)
        );
        $this->assertFalse($response->hasHeader('Cache-Control'));
    }

    public function testWrongMethodOnTheClientApiIsAJsonError(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/v1/rx');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('POST', $response->getHeaderLine('Allow'));
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('method_not_allowed', $body['error']['code']);
        $this->assertNotSame('', $body['error']['message']);
    }

    public function testWrongMethodOnTheParentApiIsAJsonError(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'POST', '/api/parent/v1/token', csrf: false);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->getHeaderLine('Allow'));
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('method_not_allowed', $body['error']['code']);
        $this->assertNotSame('', $body['error']['message']);
    }
}
