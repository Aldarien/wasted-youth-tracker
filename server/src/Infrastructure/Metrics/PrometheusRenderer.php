<?php

namespace Zieren\WYT\Infrastructure\Metrics;

/**
 * Renders the Prometheus text exposition format (version 0.0.4). Label values are only ever
 * fixed route-group names, status classes and numeric device ids: no names, hostnames or paths.
 */
final class PrometheusRenderer
{
    /**
     * @param list<array{route_group: string, status_class: string, bucket: int, hits: int, sum_us: int}> $httpRows
     * @param array<string, int> $events
     * @param array<int, int> $deviceLagSeconds device id => seconds since last contact
     */
    public function render(array $httpRows, array $events, array $deviceLagSeconds, int $enrolledDevices): string
    {
        $out = [];

        $series = [];
        foreach ($httpRows as $row) {
            $key = $row['route_group'] . "\0" . $row['status_class'];
            $series[$key]['group'] = $row['route_group'];
            $series[$key]['class'] = $row['status_class'];
            $series[$key]['buckets'][$row['bucket']] = ($series[$key]['buckets'][$row['bucket']] ?? 0) + $row['hits'];
            $series[$key]['sum_us'] = ($series[$key]['sum_us'] ?? 0) + $row['sum_us'];
        }
        ksort($series);

        $out[] = '# HELP wyt_http_requests_total HTTP requests by route group and status class.';
        $out[] = '# TYPE wyt_http_requests_total counter';
        foreach ($series as $s) {
            $out[] = sprintf(
                'wyt_http_requests_total{route_group="%s",status_class="%s"} %d',
                self::escape($s['group']),
                self::escape($s['class']),
                array_sum($s['buckets'])
            );
        }

        $out[] = '# HELP wyt_http_request_duration_seconds HTTP request duration (application time, not queueing).';
        $out[] = '# TYPE wyt_http_request_duration_seconds histogram';
        foreach ($series as $s) {
            $labels = sprintf('route_group="%s",status_class="%s"', self::escape($s['group']), self::escape($s['class']));
            $cumulative = 0;
            foreach (MetricsStore::BUCKETS as $index => $upperBound) {
                $cumulative += $s['buckets'][$index] ?? 0;
                $out[] = sprintf(
                    'wyt_http_request_duration_seconds_bucket{%s,le="%s"} %d',
                    $labels,
                    rtrim(rtrim(number_format($upperBound, 3, '.', ''), '0'), '.'),
                    $cumulative
                );
            }
            $cumulative += $s['buckets'][count(MetricsStore::BUCKETS)] ?? 0;
            $out[] = sprintf('wyt_http_request_duration_seconds_bucket{%s,le="+Inf"} %d', $labels, $cumulative);
            $out[] = sprintf('wyt_http_request_duration_seconds_sum{%s} %s', $labels, number_format($s['sum_us'] / 1_000_000, 6, '.', ''));
            $out[] = sprintf('wyt_http_request_duration_seconds_count{%s} %d', $labels, $cumulative);
        }

        $out[] = '# HELP wyt_http_exceptions_total Requests that ended in an unhandled exception.';
        $out[] = '# TYPE wyt_http_exceptions_total counter';
        $out[] = 'wyt_http_exceptions_total ' . ($events[MetricsStore::EVENT_EXCEPTIONS] ?? 0);
        $out[] = '# HELP wyt_db_errors_total Requests that failed because of a database error.';
        $out[] = '# TYPE wyt_db_errors_total counter';
        $out[] = 'wyt_db_errors_total ' . ($events[MetricsStore::EVENT_DB_ERRORS] ?? 0);

        $out[] = '# HELP wyt_devices_enrolled Enrolled, not revoked devices.';
        $out[] = '# TYPE wyt_devices_enrolled gauge';
        $out[] = 'wyt_devices_enrolled ' . $enrolledDevices;
        $out[] = '# HELP wyt_device_last_seen_lag_seconds Seconds since an enrolled device last contacted the server.';
        $out[] = '# TYPE wyt_device_last_seen_lag_seconds gauge';
        ksort($deviceLagSeconds);
        foreach ($deviceLagSeconds as $deviceId => $lag) {
            $out[] = sprintf('wyt_device_last_seen_lag_seconds{device="%d"} %d', $deviceId, max(0, $lag));
        }

        return implode("\n", $out) . "\n";
    }

    private static function escape(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }
}
