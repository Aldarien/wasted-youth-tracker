<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Zieren\WYT\Infrastructure\Http\MetricsMiddleware;
use Zieren\WYT\Infrastructure\Metrics\MetricsStore;
use Zieren\WYT\Infrastructure\Metrics\PrometheusRenderer;
use Zieren\WYT\Infrastructure\Persistence\Connection;

final class MetricsTest extends TestCase
{
    public function testBucketIndexUsesUpperBoundsAndInfinity(): void
    {
        $this->assertSame(0, MetricsStore::bucketIndex(0.001));
        $this->assertSame(0, MetricsStore::bucketIndex(0.005));
        $this->assertSame(1, MetricsStore::bucketIndex(0.0051));
        $this->assertSame(10, MetricsStore::bucketIndex(10.0));
        $this->assertSame(11, MetricsStore::bucketIndex(10.1));
    }

    public function testRouteGroupsAreFixedVocabulary(): void
    {
        $this->assertSame('v1_rx', MetricsMiddleware::routeGroup('/v1/rx'));
        $this->assertSame('v1_rx', MetricsMiddleware::routeGroup('/v1/rx/'));
        $this->assertSame('parent_api', MetricsMiddleware::routeGroup('/api/parent/v1/token'));
        $this->assertSame('parent_api', MetricsMiddleware::routeGroup('/api/parent/anything/else'));
        $this->assertSame('index', MetricsMiddleware::routeGroup('/'));
        $this->assertSame('other', MetricsMiddleware::routeGroup('/wp-login.php'));
        $this->assertSame('other', MetricsMiddleware::routeGroup('/v1/rx/../../etc/passwd'));
        $this->assertSame('4xx', MetricsMiddleware::statusClass(404));
    }

    public function testRendererOutputsCumulativeBucketsAndDeviceLagOnly(): void
    {
        $rows = [
            ['route_group' => 'v1_rx', 'status_class' => '2xx', 'bucket' => 0, 'hits' => 2, 'sum_us' => 4000],
            ['route_group' => 'v1_rx', 'status_class' => '2xx', 'bucket' => 3, 'hits' => 1, 'sum_us' => 40000],
            ['route_group' => 'v1_rx', 'status_class' => '2xx', 'bucket' => 11, 'hits' => 1, 'sum_us' => 12000000],
        ];
        $text = (new PrometheusRenderer())->render($rows, ['db_errors' => 3], [7 => 125, 2 => 5], 2);

        $this->assertStringContainsString('wyt_http_requests_total{route_group="v1_rx",status_class="2xx"} 4', $text);
        $this->assertStringContainsString('le="0.005"} 2', $text);
        $this->assertStringContainsString('le="0.05"} 3', $text);
        $this->assertStringContainsString('le="10"} 3', $text);
        $this->assertStringContainsString('le="+Inf"} 4', $text);
        $this->assertStringContainsString('_sum{route_group="v1_rx",status_class="2xx"} 12.044000', $text);
        $this->assertStringContainsString('wyt_db_errors_total 3', $text);
        $this->assertStringContainsString('wyt_http_exceptions_total 0', $text);
        $this->assertStringContainsString('wyt_device_last_seen_lag_seconds{device="7"} 125', $text);
        $this->assertStringContainsString('wyt_devices_enrolled 2', $text);
        $this->assertStringEndsWith("\n", $text);
    }

    public function testFailingStoreNeverFailsTheRequest(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('rawQuery')->willThrowException(new RuntimeException('db down'));
        $middleware = new MetricsMiddleware(new MetricsStore($connection), new NullLogger());

        $response = $middleware->process(new ServerRequest('GET', '/v1/rx'), $this->handler(new Response(204)));

        $this->assertSame(204, $response->getStatusCode());
    }

    public function testHandlerExceptionIsRethrownAndCountedAsDbErrorForPdo(): void
    {
        $calls = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('rawQuery')->willReturnCallback(function (string $sql, ...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $middleware = new MetricsMiddleware(new MetricsStore($connection), new NullLogger());
        $boom = new RuntimeException('wrapped', 0, new PDOException('gone away'));

        try {
            $middleware->process(new ServerRequest('GET', '/v1/rx'), $this->handler(null, $boom));
            $this->fail('exception expected');
        } catch (RuntimeException $caught) {
            $this->assertSame($boom, $caught);
        }

        $this->assertSame(['v1_rx', '5xx'], array_slice($calls[0], 0, 2));
        $this->assertSame([MetricsStore::EVENT_EXCEPTIONS], $calls[1]);
        $this->assertSame([MetricsStore::EVENT_DB_ERRORS], $calls[2]);
    }

    public function testProbesAndScrapesAreNotRecorded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('rawQuery');
        $middleware = new MetricsMiddleware(new MetricsStore($connection), new NullLogger());
        foreach (['/health', '/ready', '/metrics'] as $path) {
            $middleware->process(new ServerRequest('GET', $path), $this->handler(new Response(200)));
        }
    }

    private function handler(?Response $response, ?\Throwable $throw = null): RequestHandlerInterface
    {
        return new class ($response, $throw) implements RequestHandlerInterface {
            public function __construct(private readonly ?Response $response, private readonly ?\Throwable $throw)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                return $this->response ?? new Response(200);
            }
        };
    }
}
