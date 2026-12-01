<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use DateTimeImmutable;
use Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface;

class PdoReportQueryRepository implements ReportQueryRepositoryInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function intervals(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $rows = $this->connection->query(
            'SELECT GREATEST(%i1, from_ts) AS from_ts, LEAST(%i2, to_ts) AS to_ts, class_id, name, hostname
             FROM activity JOIN classes ON class_id = id
             WHERE user = %s0 AND title != "" AND to_ts > %i1 AND from_ts < %i2
             ORDER BY from_ts',
            $userId,
            $fromTs,
            $toTs
        );
        return array_values(array_map(static fn (array $r): array => [
            'from' => (int) $r['from_ts'],
            'to' => (int) $r['to_ts'],
            'classId' => (int) $r['class_id'],
            'className' => (string) $r['name'],
            'hostname' => $r['hostname'] === null || $r['hostname'] === '' ? null : (string) $r['hostname'],
        ], $rows));
    }
}
