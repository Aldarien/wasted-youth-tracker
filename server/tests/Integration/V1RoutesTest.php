<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Slim\App;

final class V1RoutesTest extends TestCase
{
    private static ?App $app = null;

    public function testEnrollIsStubbedWithJsonError(): void
    {
        $response = $this->app()->handle(new ServerRequest('POST', '/v1/enroll'));

        $this->assertSame(501, $response->getStatusCode());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('not_implemented', $body['error']['code']);
    }

    public function testConfigDelegatesToLegacyServiceAndRejectsMissingUser(): void
    {
        $response = $this->app()->handle(new ServerRequest('GET', '/v1/config'));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testRxDelegatesToLegacyServiceAndRejectsEmptyBody(): void
    {
        $response = $this->app()->handle(new ServerRequest('POST', '/v1/rx'));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUnknownMethodOnV1RouteIsNotRouted(): void
    {
        $this->expectException(\Slim\Exception\HttpMethodNotAllowedException::class);
        $this->app()->handle(new ServerRequest('GET', '/v1/rx'));
    }

    private function app(): App
    {
        if (self::$app === null) {
            $bootstrap = dirname(__DIR__, 2) . '/bootstrap';
            require_once $bootstrap . '/composer.php';
            self::$app = \Zieren\WYT\Infrastructure\Http\App::create($bootstrap);
            (require $bootstrap . '/routes.php')(self::$app);
        }
        return self::$app;
    }
}
