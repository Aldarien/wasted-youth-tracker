<?php

namespace Zieren\WYT\Infrastructure\Http;

use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpException;
use Throwable;
use Zieren\WYT\Infrastructure\Metrics\MetricsStore;

/**
 * Records one metrics row per request (route group, status class, duration). Recording is
 * best effort: any failure is logged at warning level and never affects the response.
 * Probes and the scrape endpoint itself are not recorded.
 */
final class MetricsMiddleware implements MiddlewareInterface
{
    private const SKIPPED = ['/health', '/ready', '/metrics'];

    public function __construct(
        private readonly MetricsStore $store,
        private readonly LoggerInterface $logger
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (in_array($path, self::SKIPPED, true)) {
            return $handler->handle($request);
        }

        $startedAt = microtime(true);
        try {
            $response = $handler->handle($request);
        } catch (Throwable $exception) {
            // Slim's routing raises 404/405 as exceptions (there is no error middleware): those are
            // client errors, not application failures.
            if ($exception instanceof HttpException && $exception->getCode() >= 400 && $exception->getCode() < 500) {
                $this->record(self::routeGroup($path), self::statusClass($exception->getCode()), $startedAt);
                throw $exception;
            }
            $this->record(self::routeGroup($path), '5xx', $startedAt, $exception);
            throw $exception;
        }

        $this->record(self::routeGroup($path), self::statusClass($response->getStatusCode()), $startedAt);
        return $response;
    }

    /** A fixed vocabulary, so a scanner probing random paths cannot create unbounded label values. */
    public static function routeGroup(string $path): string
    {
        $path = rtrim($path, '/') ?: '/';
        return match (true) {
            $path === '/' => 'index',
            $path === '/devices' => 'devices',
            $path === '/config', $path === '/rx' => 'legacy_client',
            $path === '/v1/enroll' => 'v1_enroll',
            $path === '/v1/config' => 'v1_config',
            $path === '/v1/rx' => 'v1_rx',
            $path === '/v1/client-package' => 'v1_client_package',
            str_starts_with($path, '/api/parent/') => 'parent_api',
            in_array($path, ['/login', '/logout', '/setup'], true) => 'auth',
            in_array($path, ['/charts', '/export/activity.csv', '/suggestions', '/report', '/alerts'], true) => 'admin',
            default => 'other',
        };
    }

    public static function statusClass(int $status): string
    {
        return intdiv($status, 100) . 'xx';
    }

    private function record(string $group, string $class, float $startedAt, ?Throwable $exception = null): void
    {
        try {
            $this->store->recordRequest($group, $class, microtime(true) - $startedAt);
            if ($exception !== null) {
                $this->store->recordEvent(MetricsStore::EVENT_EXCEPTIONS);
                if (self::isDatabaseError($exception)) {
                    $this->store->recordEvent(MetricsStore::EVENT_DB_ERRORS);
                }
            }
        } catch (Throwable $metricsFailure) {
            $this->logger->warning('Recording metrics failed', ['exception' => $metricsFailure]);
        }
    }

    private static function isDatabaseError(Throwable $exception): bool
    {
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException) {
                return true;
            }
        }
        return false;
    }
}
