<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\Classification;

interface ClassificationRepositoryInterface
{
    public function save(Classification $classification): int;

    public function delete(int $id): void;

    public function update(Classification $classification): void;

    /** The rule that decides a window: its site's, else the best title pattern. */
    public function findBestMatch(string $title, ?string $host = null): ?Classification;

    /** The rule listing exactly this site, in whatever activity. */
    public function findSite(string $host): ?Classification;

    /**
     * @return Classification[]
     */
    public function findByClassId(int $classId): array;

    public function findById(int $id): ?Classification;

    /**
     * @return Classification[]
     */
    public function findAll(): array;

    /**
     * @return array<int, list<Classification>>
     */
    public function findAllGroupedByClassId(): array;
}
