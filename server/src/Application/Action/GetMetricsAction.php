<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\Metrics\MetricsStore;
use Zieren\WYT\Infrastructure\Metrics\PrometheusRenderer;

/**
 * GET /metrics in the Prometheus text format, protected by `Authorization: Bearer <METRICS_TOKEN>`.
 * Without a (long enough) token the endpoint does not exist (404), so it is off by default.
 */
final class GetMetricsAction
{
    public const MIN_TOKEN_LENGTH = 16;

    public function __construct(
        private readonly MetricsStore $store,
        private readonly DeviceRepositoryInterface $devices,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly EnvironmentConfig $config
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $token = $this->config->getString('METRICS_TOKEN');
        } catch (Throwable $exception) {
            $this->logger->error('METRICS_TOKEN cannot be read', ['exception' => $exception]);
            return $response->withStatus(404);
        }
        if ($token === null || $token === '') {
            return $response->withStatus(404);
        }
        if (strlen($token) < self::MIN_TOKEN_LENGTH) {
            $this->logger->error('METRICS_TOKEN is shorter than ' . self::MIN_TOKEN_LENGTH . ' characters; /metrics stays disabled');
            return $response->withStatus(404);
        }

        $header = $request->getHeaderLine('Authorization');
        $given = preg_match('/^Bearer\s+(\S+)$/i', $header, $match) === 1 ? $match[1] : '';
        // Hash both sides so the comparison is constant-time and independent of the length.
        if (!hash_equals(hash('sha256', $token), hash('sha256', $given))) {
            return $response
                ->withStatus(401)
                ->withHeader('WWW-Authenticate', 'Bearer realm="metrics"');
        }

        try {
            $now = $this->clock->now()->getTimestamp();
            $lags = [];
            $enrolled = 0;
            foreach ($this->devices->all() as $device) {
                if ($device->status() !== \Zieren\WYT\Domain\Entity\Device::STATUS_ACTIVE) {
                    continue;
                }
                $enrolled++;
                if ($device->id !== null && $device->lastSeenAt !== null) {
                    $lags[$device->id] = $now - $device->lastSeenAt;
                }
            }
            $body = (new PrometheusRenderer())->render($this->store->httpRows(), $this->store->events(), $lags, $enrolled);
        } catch (Throwable $exception) {
            $this->logger->error('Rendering metrics failed', ['exception' => $exception]);
            return $response->withStatus(500);
        }

        $response->getBody()->write($body);
        return $response
            ->withHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(200);
    }
}
