<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface;

/** In-memory ActivityHistoryRepositoryInterface: rows per user, filtered and paged like the SQL. */
final class FakeActivityHistoryRepository implements ActivityHistoryRepositoryInterface
{
    /** @var array<string, list<array{from: int, to: int, class: string, title: string, hostname: ?string}>> */
    public array $rows = [];
    public int $pageCalls = 0;

    public function add(string $user, int $from, int $to, string $title = 'title', string $class = 'Default', ?string $host = null): void
    {
        $this->rows[$user][] = ['from' => $from, 'to' => $to, 'class' => $class, 'title' => $title, 'hostname' => $host];
    }

    public function queryIntervals(string $userId, int $fromTs, int $toTs): array
    {
        $out = [];
        foreach ($this->rows[$userId] ?? [] as $r) {
            if ($r['title'] !== '' && $r['to'] > $fromTs && $r['from'] < $toTs) {
                $out[] = [$r['from'], $r['to']];
            }
        }
        return $out;
    }

    public function queryHistoryPage(string $userId, int $fromTs, int $toTs, int $afterFromTs, string $afterTitle, int $limit): array
    {
        $this->pageCalls++;
        $rows = array_filter(
            $this->rows[$userId] ?? [],
            static fn (array $r): bool => $r['title'] !== '' && $r['to'] > $fromTs && $r['from'] < $toTs
                && ($r['from'] > $afterFromTs || ($r['from'] === $afterFromTs && strcmp($r['title'], $afterTitle) > 0))
        );
        usort($rows, static fn (array $a, array $b): int => [$a['from'], $a['title']] <=> [$b['from'], $b['title']]);
        return array_slice($rows, 0, $limit);
    }

    /** @var list<array{from: int, to: int, class: string, title: string, hostname: ?string, device: ?string}> */
    public array $newest = [];
    /** @var list<array{from: int, to: int, limit: int, offset: int}> */
    public array $newestCalls = [];

    public function queryNewestPage(string $userId, int $fromTs, int $toTs, int $limit, int $offset): array
    {
        $this->newestCalls[] = ['from' => $fromTs, 'to' => $toTs, 'limit' => $limit, 'offset' => $offset];
        return array_slice($this->newest, $offset, $limit);
    }
}
