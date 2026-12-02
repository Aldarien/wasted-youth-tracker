<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

class PdoAlertRepository implements AlertRepositoryInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function raise(Alert $alert): bool
    {
        $this->connection->rawQuery(
            'INSERT IGNORE INTO alerts (type, condition_key, message, created_at) VALUES (%s, %s, %s, %i)',
            $alert->type->value,
            $alert->conditionKey,
            mb_substr($alert->message, 0, 512),
            $alert->createdAt
        );
        $row = $this->connection->queryFirstRow('SELECT ROW_COUNT() AS n');
        return $row !== null && (int) $row['n'] > 0;
    }

    public function unacknowledged(int $limit = 50): array
    {
        return $this->map($this->connection->query(
            'SELECT * FROM alerts WHERE acknowledged_at IS NULL ORDER BY created_at DESC, id DESC LIMIT %i',
            $limit
        ));
    }

    public function has(string $conditionKey): bool
    {
        return $this->connection->queryFirstRow('SELECT 1 AS x FROM alerts WHERE condition_key = %s', $conditionKey) !== null;
    }

    public function acknowledge(int $id, int $now): void
    {
        $this->connection->update('alerts', ['acknowledged_at' => $now], 'id = %i AND acknowledged_at IS NULL', $id);
    }

    public function acknowledgeAll(int $now): void
    {
        // A child's request for more time is only answered by the parent, never by "dismiss all".
        $this->connection->update(
            'alerts',
            ['acknowledged_at' => $now],
            'acknowledged_at IS NULL AND type <> %s',
            'time_request'
        );
    }

    public function pendingEmail(int $sinceTs, int $limit = 50): array
    {
        return $this->map($this->connection->query(
            'SELECT * FROM alerts WHERE emailed_at IS NULL AND created_at >= %i ORDER BY created_at, id LIMIT %i',
            $sinceTs,
            $limit
        ));
    }

    public function markEmailed(array $ids, int $now): void
    {
        if ($ids !== []) {
            $this->connection->update('alerts', ['emailed_at' => $now], 'id IN %li', $ids);
        }
    }

    public function pendingPush(int $sinceTs, int $limit = 50): array
    {
        return $this->map($this->connection->query(
            'SELECT * FROM alerts WHERE pushed_at IS NULL AND created_at >= %i ORDER BY created_at DESC, id DESC LIMIT %i',
            $sinceTs,
            $limit
        ));
    }

    public function markPushed(array $ids, int $now): void
    {
        if ($ids !== []) {
            $this->connection->update('alerts', ['pushed_at' => $now], 'id IN %li', $ids);
        }
    }

    public function pruneAcknowledgedBefore(int $cutoff): void
    {
        $this->connection->delete('alerts', 'acknowledged_at IS NOT NULL AND created_at < %i', $cutoff);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<Alert>
     */
    private function map(array $rows): array
    {
        return array_values(array_map(static fn (array $r): Alert => new Alert(
            (int) $r['id'],
            AlertType::from((string) $r['type']),
            (string) $r['condition_key'],
            (string) $r['message'],
            (int) $r['created_at'],
            $r['acknowledged_at'] === null ? null : (int) $r['acknowledged_at'],
            $r['emailed_at'] === null ? null : (int) $r['emailed_at']
        ), $rows));
    }
}
