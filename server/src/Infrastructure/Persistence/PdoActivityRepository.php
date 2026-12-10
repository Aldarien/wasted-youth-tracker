<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use DateTimeImmutable;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Repository\ActivityPruningRepositoryInterface;
use Zieren\WYT\Domain\Repository\ActivityReclassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface;
use Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface;

class PdoActivityRepository implements
    ActivityRecordRepositoryInterface,
    ActivityQueryRepositoryInterface,
    \Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface,
    ActivityPruningRepositoryInterface,
    ActivityReclassificationRepositoryInterface,
    \Zieren\WYT\Domain\Repository\WindowTitleSearchRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function searchTitles(string $regex, \DateTimeImmutable $from, int $limit): array
    {
        RegexCheck::assertValid($this->connection, $regex);
        $since = $from->getTimestamp();
        $counts = $this->connection->queryFirstRow(
            'SELECT COUNT(*) AS total, COALESCE(SUM(title REGEXP %s), 0) AS matched '
            . 'FROM (SELECT DISTINCT title FROM activity WHERE to_ts >= %i) AS seen',
            $regex,
            $since
        );
        $rows = $this->connection->query(
            'SELECT title FROM activity WHERE to_ts >= %i AND title REGEXP %s '
            . 'GROUP BY title ORDER BY MAX(to_ts) DESC, title LIMIT %i',
            $since,
            $regex,
            $limit
        );
        return [
            'matched' => (int) ($counts['matched'] ?? 0),
            'total' => (int) ($counts['total'] ?? 0),
            'titles' => array_values(array_map(static fn (array $row): string => (string) $row['title'], $rows)),
        ];
    }

    public function save(ActivityRecord $record): void
    {
        $this->connection->replace('activity', [[
            'user' => $record->userId,
            'seq' => $record->seq,
            'from_ts' => $record->fromTs,
            'to_ts' => $record->toTs,
            'class_id' => $record->classId,
            'title' => $record->title,
            'hostname' => $record->hostname,
            'device_id' => $record->deviceId,
            'process' => $record->source?->process,
            'path' => $record->source?->path,
            'url' => $record->source?->url,
        ]]);
    }

    public function saveBatch(array $records): void
    {
        $data = [];
        foreach ($records as $record) {
            $data[] = [
                'user' => $record->userId,
                'seq' => $record->seq,
                'from_ts' => $record->fromTs,
                'to_ts' => $record->toTs,
                'class_id' => $record->classId,
                'title' => $record->title,
                'hostname' => $record->hostname,
                'device_id' => $record->deviceId,
                'process' => $record->source?->process,
                'path' => $record->source?->path,
                'url' => $record->source?->url,
            ];
        }
        if ($data) {
            $this->connection->replace('activity', $data);
        }
    }

    public function getMaxSequence(string $userId): ?int
    {
        $row = $this->connection->queryFirstRow(
            'SELECT MAX(seq) AS seq FROM activity WHERE user = %s',
            $userId
        );
        if (!$row || $row['seq'] === null) {
            return null;
        }
        return (int) $row['seq'];
    }

    public function getLatestTimestamp(string $userId): ?int
    {
        $row = $this->connection->queryFirstRow(
            'SELECT MAX(to_ts) AS ts FROM activity WHERE user = %s',
            $userId
        );
        if (!$row || $row['ts'] === null) {
            return null;
        }
        return (int) $row['ts'];
    }

    public function findRecentByTitles(string $userId, int $previousSeq, int $sinceTs, array $titles): array
    {
        if (!$titles) {
            return [];
        }
        $rows = $this->connection->query('
            SELECT title, from_ts
            FROM activity
            WHERE user = %s
            AND seq = %i
            AND to_ts >= %i
            AND title IN %ls',
            $userId,
            $previousSeq,
            $sinceTs,
            $titles
        );
        return array_map(fn ($row) => ['title' => $row['title'], 'from_ts' => (int) $row['from_ts']], $rows);
    }

    public function concludePreviousRecords(string $userId, int $previousSeq, int $timestamp, int $sinceTs): void
    {
        $this->connection->rawQuery('
            UPDATE activity
            SET to_ts = %i
            WHERE user = %s
            AND seq = %i
            AND to_ts >= %i',
            $timestamp,
            $userId,
            $previousSeq,
            $sinceTs
        );
    }

    public function queryTimeSpentByLimitAndDate(string $userId, DateTimeImmutable $from, ?DateTimeImmutable $to): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to ? $to->getTimestamp() : PHP_INT_MAX;
        return $this->connection->query('
            SELECT
                limit_id,
                GREATEST(%i1, from_ts) AS from_ts,
                LEAST(%i2, to_ts) AS to_ts
            FROM activity
            LEFT JOIN (
                SELECT class_id, limit_id
                FROM mappings
                JOIN limits ON mappings.limit_id = limits.id
                WHERE user = %s0
            ) user_mappings
            ON activity.class_id = user_mappings.class_id
            WHERE user = %s0
            AND title != ""
            AND (
                (%i1 <= from_ts AND from_ts < %i2)
                OR
                (%i1 < to_ts AND to_ts <= %i2)
                OR
                (from_ts < %i1 AND %i2 <= to_ts)
            )
            ORDER BY from_ts, to_ts',
            $userId,
            $fromTs,
            $toTs
        );
    }

    public function queryTimeSpentByTitle(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $rows = $this->connection->query('
            SELECT
                title,
                name,
                SUM(LEAST(%i2, to_ts) - GREATEST(%i1, from_ts)) AS sum_s,
                MAX(LEAST(%i2, to_ts)) AS ts_last_seen
            FROM activity
            JOIN classes ON class_id = id
            WHERE user = %s0
            AND title != ""
            AND (
                (%i1 <= from_ts AND from_ts < %i2)
                OR
                (%i1 < to_ts AND to_ts <= %i2)
                OR
                (from_ts < %i1 AND %i2 <= to_ts)
            )
            GROUP BY title, name
            ORDER BY ts_last_seen DESC, sum_s DESC, title',
            $userId,
            $fromTs,
            $toTs
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                date('Y-m-d H:i:s', (int) $row['ts_last_seen']),
                (int) $row['sum_s'],
                $row['name'],
                $row['title'],
            ];
        }
        return $result;
    }

    public function queryTitleSequence(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $rows = $this->connection->query('
            SELECT from_ts, to_ts, classes.name AS name, title, hostname, devices.name AS device, process, path, url
            FROM activity
            JOIN classes ON class_id = classes.id
            LEFT JOIN devices ON devices.id = activity.device_id
            WHERE user = %s0
            AND title != ""
            AND (
                (%i1 <= from_ts AND from_ts < %i2)
                OR
                (%i1 < to_ts AND to_ts <= %i2)
                OR
                (from_ts < %i1 AND %i2 <= to_ts)
            )
            ORDER BY to_ts DESC, from_ts, title',
            $userId,
            $fromTs,
            $toTs
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                (int) $row['from_ts'],
                (int) $row['to_ts'],
                $row['name'],
                $row['title'],
                $row['hostname'],
                $row['device'],
                $row['process'],
                $row['path'],
                $row['url'],
            ];
        }
        return $result;
    }

    public function queryTopUnclassified(string $userId, DateTimeImmutable $from, DateTimeImmutable $to, bool $orderBySum, int $num): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $orderBy = $orderBySum
            ? 'ORDER BY sum_s DESC, ts_last_seen DESC, title'
            : 'ORDER BY ts_last_seen DESC, sum_s DESC, title';
        $rows = $this->connection->query("
            SELECT
                title,
                name,
                SUM(LEAST(%i2, to_ts) - GREATEST(%i1, from_ts)) AS sum_s,
                MAX(LEAST(%i2, to_ts)) AS ts_last_seen
            FROM activity
            JOIN classes ON class_id = id
            WHERE user = %s0
            AND title != ''
            AND class_id = 1
            AND (
                (%i1 <= from_ts AND from_ts < %i2)
                OR
                (%i1 < to_ts AND to_ts <= %i2)
                OR
                (from_ts < %i1 AND %i2 <= to_ts)
            )
            GROUP BY title, name
            $orderBy
            LIMIT %i3",
            $userId,
            $fromTs,
            $toTs,
            $num
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                (int) $row['sum_s'],
                $row['title'],
                date('Y-m-d H:i:s', (int) $row['ts_last_seen']),
            ];
        }
        return $result;
    }

    public function queryIntervals(string $userId, int $fromTs, int $toTs): array
    {
        $rows = $this->connection->query(
            "SELECT from_ts, to_ts FROM activity
            WHERE user = %s AND title != '' AND to_ts > %i AND from_ts < %i
            ORDER BY from_ts, title",
            $userId,
            $fromTs,
            $toTs
        );
        return array_map(static fn (array $r): array => [(int) $r['from_ts'], (int) $r['to_ts']], $rows);
    }

    public function queryHistoryPage(
        string $userId,
        int $fromTs,
        int $toTs,
        int $afterFromTs,
        string $afterTitle,
        int $limit
    ): array {
        $rows = $this->connection->query(
            "SELECT from_ts, to_ts, name, title, hostname
            FROM activity
            JOIN classes ON class_id = id
            WHERE user = %s0 AND title != '' AND to_ts > %i1 AND from_ts < %i2
            AND (from_ts > %i3 OR (from_ts = %i3 AND title > %s4))
            ORDER BY from_ts, title
            LIMIT %i5",
            $userId,
            $fromTs,
            $toTs,
            $afterFromTs,
            $afterTitle,
            $limit
        );
        return array_map(static fn (array $r): array => [
            'from' => (int) $r['from_ts'],
            'to' => (int) $r['to_ts'],
            'class' => (string) $r['name'],
            'title' => (string) $r['title'],
            'hostname' => $r['hostname'] === null ? null : (string) $r['hostname'],
        ], $rows);
    }

    public function queryNewestPage(string $userId, int $fromTs, int $toTs, int $limit, int $offset): array
    {
        $rows = $this->connection->query(
            "SELECT from_ts, to_ts, classes.name AS name, title, hostname, devices.name AS device, process, path, url
            FROM activity
            JOIN classes ON class_id = classes.id
            LEFT JOIN devices ON devices.id = activity.device_id
            WHERE user = %s0 AND title != '' AND to_ts > %i1 AND from_ts < %i2
            ORDER BY from_ts DESC, title
            LIMIT %i3 OFFSET %i4",
            $userId,
            $fromTs,
            $toTs,
            $limit,
            $offset
        );
        return array_map(static fn (array $r): array => [
            'from' => (int) $r['from_ts'],
            'to' => (int) $r['to_ts'],
            'class' => (string) $r['name'],
            'title' => (string) $r['title'],
            'hostname' => $r['hostname'] === null ? null : (string) $r['hostname'],
            'device' => $r['device'] === null ? null : (string) $r['device'],
            'process' => $r['process'] === null ? null : (string) $r['process'],
            'path' => $r['path'] === null ? null : (string) $r['path'],
            'url' => $r['url'] === null ? null : (string) $r['url'],
        ], $rows);
    }

    public function prune(DateTimeImmutable $before): void
    {
        $this->connection->delete('activity', 'to_ts < %i', $before->getTimestamp());
    }

    public function findWindowsAfter(DateTimeImmutable $fromTime): array
    {
        return self::windows($this->connection->query(
            'SELECT DISTINCT title, COALESCE(hostname, "") AS host FROM activity WHERE title != "" AND to_ts > %i',
            $fromTime->getTimestamp()
        ));
    }

    public function findWindowsByClass(int $classId): array
    {
        return self::windows($this->connection->query(
            'SELECT DISTINCT title, COALESCE(hostname, "") AS host FROM activity WHERE class_id = %i',
            $classId
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{title: string, host: string}>
     */
    private static function windows(array $rows): array
    {
        return array_values(array_map(
            static fn (array $r): array => ['title' => (string) $r['title'], 'host' => (string) $r['host']],
            $rows
        ));
    }

    public function updateClassForWindowAfter(
        string $title,
        string $host,
        int $classId,
        DateTimeImmutable $fromTime
    ): void {
        $this->connection->update(
            'activity',
            ['class_id' => $classId],
            'title = %s AND COALESCE(hostname, "") = %s AND to_ts > %i',
            $title,
            $host,
            $fromTime->getTimestamp()
        );
    }

    public function updateClassForWindow(string $title, string $host, int $fromClassId, int $toClassId): void
    {
        $this->connection->update(
            'activity',
            ['class_id' => $toClassId],
            'title = %s AND COALESCE(hostname, "") = %s AND class_id = %i',
            $title,
            $host,
            $fromClassId
        );
    }
}
