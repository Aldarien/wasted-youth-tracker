<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

class MappingManagementService implements MappingManagementServiceInterface
{
    public function __construct(
        private readonly ClassLimitMappingRepositoryInterface $mappingRepository,
        private readonly UserRepositoryInterface $userRepository
    ) {
    }

    public function addMapping(int $classId, int $limitId): void
    {
        $this->mappingRepository->addMapping($classId, $limitId);
    }

    public function removeMapping(int $classId, int $limitId): void
    {
        // Unsorted use ("Everything else") always counts against the Total; any other activity may
        // be switched off, to give it a limit of its own (the client waits for that time).
        if ($classId === Defaults::DEFAULT_CLASS_ID) {
            foreach ($this->userRepository->findAll() as $user) {
                if ($user->totalLimitId === $limitId) {
                    return;
                }
            }
        }
        $this->mappingRepository->removeMapping($classId, $limitId);
    }
}
