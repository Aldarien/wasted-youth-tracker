<?php

namespace Zieren\WYT\Domain\Repository;

use DateTimeImmutable;

/** History as it is sorted into activities: by window title and site ('' when no site is known). */
interface ActivityReclassificationRepositoryInterface
{
    /**
     * @return list<array{title: string, host: string}>
     */
    public function findWindowsAfter(DateTimeImmutable $fromTime): array;

    /**
     * @return list<array{title: string, host: string}>
     */
    public function findWindowsByClass(int $classId): array;

    public function updateClassForWindowAfter(
        string $title,
        string $host,
        int $classId,
        DateTimeImmutable $fromTime
    ): void;

    public function updateClassForWindow(string $title, string $host, int $fromClassId, int $toClassId): void;
}
