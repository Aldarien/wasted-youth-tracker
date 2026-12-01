<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;

final class MetricsEndpointTest extends WebTestCase
{
    private const TOKEN = 'scrape-token-0123456789';

    protected function tearDown(): void
    {
        foreach (['METRICS_TOKEN', 'METRICS_TOKEN_FILE', 'FORCE_HTTPS'] as $name) {
            unset($_ENV[$name]);
            putenv($name);
        }
        parent::tearDown();
    }

    private function setEnv(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }

    private function scrape(App $app, ?string $token = self::TOKEN): ResponseInterface
    {
        $request = new ServerRequest('GET', '/metrics');
        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        return $app->handle($request);
    }

    public function testDisabledWhenTokenUnset(): void
    {
        $app = $this->buildApp();
        $this->assertSame(404, $this->scrape($app)->getStatusCode());
    }

    public function testTooShortTokenKeepsEndpointDisabled(): void
    {
        $this->setEnv('METRICS_TOKEN', 'short');
        $app = $this->buildApp();
        $this->assertSame(404, $this->scrape($app, 'short')->getStatusCode());
    }

    public function testRejectsMissingAndWrongToken(): void
    {
        $this->setEnv('METRICS_TOKEN', self::TOKEN);
        $app = $this->buildApp();
        $this->assertSame(401, $this->scrape($app, null)->getStatusCode());
        $wrong = $this->scrape($app, 'wrong-token-0123456789');
        $this->assertSame(401, $wrong->getStatusCode());
        $this->assertStringContainsString('Bearer', $wrong->getHeaderLine('WWW-Authenticate'));
    }

    public function testTokenFromFileVariant(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'wytmetrics');
        file_put_contents($file, self::TOKEN . "\n");
        $this->setEnv('METRICS_TOKEN_FILE', $file);
        try {
            $app = $this->buildApp();
            $this->assertSame(200, $this->scrape($app)->getStatusCode());
        } finally {
            unlink($file);
        }
    }

    public function testCountsRequestsAndExposesFormat(): void
    {
        $this->setEnv('METRICS_TOKEN', self::TOKEN);
        $app = $this->buildApp();
        $app->handle(new ServerRequest('POST', '/v1/enroll'));
        try {
            $app->handle(new ServerRequest('GET', '/no/such/Zoe-secret-name'));
            $this->fail('Slim raises 404 as an exception');
        } catch (\Slim\Exception\HttpNotFoundException) {
        }
        $app->handle(new ServerRequest('GET', '/health'));

        $response = $this->scrape($app);
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/plain; version=0.0.4', $response->getHeaderLine('Content-Type'));
        $this->assertMatchesRegularExpression('/wyt_http_requests_total\{route_group="v1_enroll",status_class="[45]xx"\} 1/', $body);
        $this->assertMatchesRegularExpression('/wyt_http_requests_total\{route_group="other",status_class="4xx"\} 1/', $body);
        $this->assertStringNotContainsString('health', $body);
        $this->assertStringNotContainsString('Zoe', $body);
        $this->assertStringContainsString('wyt_http_request_duration_seconds_count', $body);
        $this->assertStringContainsString('wyt_db_errors_total 0', $body);
        $this->assertStringContainsString('wyt_http_exceptions_total 0', $body);
        $this->assertStringNotContainsString('route_group="metrics"', $body);
    }

    public function testDeviceLagGaugeUsesDeviceIdOnly(): void
    {
        $this->setEnv('METRICS_TOKEN', self::TOKEN);
        $devices = new PdoDeviceRepository($this->connection);
        $seen = $devices->add(new Device(null, 'Kid-Laptop-Zoe', 'k1', null, time() - 1000, time() - 900, time() - 120));
        $never = $devices->add(new Device(null, 'Never', 'k2', null, time() - 1000, time() - 900, null));
        $revoked = $devices->add(new Device(null, 'Gone', 'k3', null, time() - 1000, time() - 900, time() - 50, time() - 10));
        $app = $this->buildApp();

        $body = (string) $this->scrape($app)->getBody();

        $this->assertMatchesRegularExpression('/wyt_device_last_seen_lag_seconds\{device="' . $seen->id . '"\} 1[2-3]\d\b/', $body);
        $this->assertStringNotContainsString('device="' . $never->id . '"', $body);
        $this->assertStringNotContainsString('device="' . $revoked->id . '"', $body);
        $this->assertStringContainsString('wyt_devices_enrolled 2', $body);
        $this->assertStringNotContainsString('Zoe', $body);
        $this->assertStringNotContainsString('Kid-Laptop', $body);
    }

    public function testScrapeIsNotRedirectedToHttps(): void
    {
        $this->setEnv('FORCE_HTTPS', 'true');
        $this->setEnv('METRICS_TOKEN', self::TOKEN);
        $app = $this->buildApp();
        $this->assertSame(200, $this->scrape($app)->getStatusCode());
        $this->assertSame(308, $app->handle(new ServerRequest('GET', '/charts'))->getStatusCode());
    }

    public function testMetricsEndpointIsNotBehindParentSession(): void
    {
        $this->setEnv('METRICS_TOKEN', self::TOKEN);
        $app = $this->buildApp('session');
        $this->assertSame(200, $this->scrape($app)->getStatusCode());
    }
}
