<?php

namespace Zieren\WYT\Application\ViewModel;

use Zieren\WYT\Application\Query\ActivityHistoryService;

/**
 * The variables of the child page (child.twig and child-limits.twig) from the answer of ParentApi::child().
 * The API gives raw facts: settings as lists of strings, instants as Unix seconds. The templates read keyed
 * limit settings and the formatted last seen, time and duration, so this turns one into the other and nothing
 * else. Pure: no clock, no database.
 */
final class ChildPagePresenter
{
    /**
     * @param array<string, mixed> $child the answer of ParentApi::child()
     * @return array<string, mixed>
     */
    public function present(array $child): array
    {
        $id = $child['id'];
        $limits = [];
        $totalLimitId = null;
        foreach ($child['limits'] as $limit) {
            $limits[$limit['limit_id']] = ['name' => $limit['name'], 'is_total' => $limit['is_total']] + self::keyed($limit['settings']);
            if ($limit['is_total']) {
                $totalLimitId = $limit['limit_id'];
            }
        }

        return [
            'child' => ['id' => $id, 'totalLimitId' => $totalLimitId],
            'status' => self::status($child['status']),
            'limits' => [$id => $limits],
            'userConfig' => [$id => self::keyed($child['settings'])],
            'scope' => ['id' => $id, 'label' => $id] + $child['access'],
            'childAccounts' => array_map(static fn (array $account): array => [
                'name' => $account['name'],
                'deviceName' => $account['device'],
                'lastSeenAt' => $account['last_seen_at'],
            ], $child['accounts']),
            'history' => self::history($child['history']),
        ];
    }

    /**
     * @param list<array{key: string, value: string}> $settings
     * @return array<string, string>
     */
    private static function keyed(array $settings): array
    {
        $keyed = [];
        foreach ($settings as $setting) {
            $keyed[$setting['key']] = $setting['value'];
        }
        return $keyed;
    }

    /**
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    private static function status(array $status): array
    {
        return [
            'lastSeen' => $status['last_seen_at'] === null ? null : date('Y-m-d H:i:s', $status['last_seen_at']),
            'isLive' => $status['live'],
            'nowTitle' => $status['now']['title'] ?? null,
            'nowClass' => $status['now']['class'] ?? null,
            'nowSite' => $status['now']['site'] ?? null,
            'unackedError' => $status['client_error'],
            'budgets' => array_map(static fn (array $limit): array => [
                'name' => $limit['name'],
                'remainingSeconds' => $limit['remaining_seconds'],
                'locked' => $limit['locked'],
                'opensAt' => $limit['opens_at'],
            ], $status['limits']),
        ];
    }

    /**
     * @param array<string, mixed> $history
     * @return array<string, mixed>
     */
    private static function history(array $history): array
    {
        $days = [];
        foreach ($history['days'] as $day) {
            $days[$day['date']] = array_map(static fn (array $entry): array => $entry + [
                'time' => date('H:i', $entry['from']),
                'duration' => ActivityHistoryService::durationLabel($entry['to'] - $entry['from']),
            ], $day['entries']);
        }
        return ['page' => $history['page'], 'hasOlder' => $history['has_older'], 'days' => $days];
    }
}
