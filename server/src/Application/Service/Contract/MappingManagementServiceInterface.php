<?php

namespace Zieren\WYT\Application\Service\Contract;

interface MappingManagementServiceInterface
{
    /** @throws \InvalidArgumentException for an unknown activity or limit, or a pair that already exists */
    public function addMapping(int $classId, int $limitId): void;

    /** Like addMapping, but a pair that already exists is fine. */
    public function ensureMapping(int $classId, int $limitId): void;

    public function removeMapping(int $classId, int $limitId): void;
}
