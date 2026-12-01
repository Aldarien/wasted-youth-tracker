<?php

namespace Zieren\WYT\Infrastructure\Metrics;

use Zieren\WYT\Infrastructure\Persistence\Connection;

/**
 * Cross-replica request metrics kept in two small MySQL tables (see docs/operations.md, "Metrics").
 *
 * `metrics_http` holds one row per (route group, status class, duration bucket) with a hit
 * count and the summed duration, so recording a request is a single indexed upsert. The row
 * count is bounded by groups x classes x buckets (a few hundred at most); nothing grows over time.
 * `metrics_events` holds named counters (exceptions, database errors).
 *
 * Callers must treat every method as best effort: wrap in try/catch, never fail a request.
 */
class MetricsStore
{
    /** Upper bounds (seconds) of the duration histogram buckets; one more bucket is +Inf. */
    public const BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    public const EVENT_EXCEPTIONS = 'exceptions';
    public const EVENT_DB_ERRORS = 'db_errors';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public static function bucketIndex(float $seconds): int
    {
        foreach (self::BUCKETS as $index => $upperBound) {
            if ($seconds <= $upperBound) {
                return $index;
            }
        }
        return count(self::BUCKETS);
    }

    public function recordRequest(string $routeGroup, string $statusClass, float $seconds): void
    {
        $this->connection->rawQuery(
            'INSERT INTO metrics_http (route_group, status_class, bucket, hits, sum_us) VALUES (?, ?, ?, 1, ?) '
            . 'ON DUPLICATE KEY UPDATE hits = hits + 1, sum_us = sum_us + VALUES(sum_us)',
            $routeGroup,
            $statusClass,
            self::bucketIndex($seconds),
            (int) round($seconds * 1_000_000)
        );
    }

    public function recordEvent(string $name): void
    {
        $this->connection->rawQuery(
            'INSERT INTO metrics_events (name, hits) VALUES (?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
            $name
        );
    }

    /**
     * @return list<array{route_group: string, status_class: string, bucket: int, hits: int, sum_us: int}>
     */
    public function httpRows(): array
    {
        $rows = [];
        foreach ($this->connection->query(
            'SELECT route_group, status_class, bucket, hits, sum_us FROM metrics_http '
            . 'ORDER BY route_group, status_class, bucket'
        ) as $row) {
            $rows[] = [
                'route_group' => (string) $row['route_group'],
                'status_class' => (string) $row['status_class'],
                'bucket' => (int) $row['bucket'],
                'hits' => (int) $row['hits'],
                'sum_us' => (int) $row['sum_us'],
            ];
        }
        return $rows;
    }

    /** @return array<string, int> */
    public function events(): array
    {
        $events = [];
        foreach ($this->connection->query('SELECT name, hits FROM metrics_events ORDER BY name') as $row) {
            $events[(string) $row['name']] = (int) $row['hits'];
        }
        return $events;
    }
}
