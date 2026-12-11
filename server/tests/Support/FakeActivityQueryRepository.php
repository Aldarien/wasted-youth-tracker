<?php

namespace Zieren\WYT\Tests\Support;

use DateTimeImmutable;
use Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface;

/**
 * In-memory ActivityQueryRepositoryInterface for unit tests. Returns canned rows per user
 * and records the time window of every call so tests can assert on it.
 */
final class FakeActivityQueryRepository implements ActivityQueryRepositoryInterface
{
    /** @var array<string, list<array{0: string, 1: int, 2: string, 3: string}>> */
    public array $timeSpentByTitle = [];
    /** @var array<string, array<int, array{0: int, 1: int, 2: string, 3: string, 4: ?string}>> */
    public array $titleSequence = [];
    /** @var array<string, array<int, array{0: int, 1: string, 2: string, 3: int}>> */
    public array $topUnclassified = [];

    /** @var list<array{user: string, from: DateTimeImmutable, to: DateTimeImmutable}> */
    public array $titleSequenceCalls = [];
    /** @var list<array{user: string, from: DateTimeImmutable, to: DateTimeImmutable}> */
    public array $topUnclassifiedCalls = [];

    public function queryTimeSpentByLimitAndDate(string $userId, DateTimeImmutable $from, ?DateTimeImmutable $to): array
    {
        return [];
    }

    public function queryTimeSpentByTitle(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->timeSpentByTitle[$userId] ?? [];
    }

    public function queryTitleSequence(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->titleSequenceCalls[] = ['user' => $userId, 'from' => $from, 'to' => $to];
        return $this->titleSequence[$userId] ?? [];
    }

    public function queryTopUnclassified(
        string $userId,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $orderBySum,
        int $num
    ): array {
        $this->topUnclassifiedCalls[] = ['user' => $userId, 'from' => $from, 'to' => $to];
        return $this->topUnclassified[$userId] ?? [];
    }
}
