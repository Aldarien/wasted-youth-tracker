<?php

namespace Zieren\WYT\Application\Event;

use Zieren\WYT\Application\Service\ActivityLimit;
use Zieren\WYT\Domain\Event\ClassRenamed;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** Keeps each child's own limit of an activity named like the activity. */
final class RenameActivityLimits
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly ClassLimitMappingRepositoryInterface $classLimitMappingRepository,
        private readonly LimitRepositoryInterface $limitRepository
    ) {
    }

    public function __invoke(ClassRenamed $event): void
    {
        foreach ($this->userRepository->findAll() as $user) {
            $userLimits = $this->configRepository->findAllLimitConfigsForUsers([$user->id])[$user->id] ?? [];
            if ($this->totalIsNamed($event->newName, $userLimits)) {
                continue;
            }
            $counted = array_map(
                'intval',
                $this->classLimitMappingRepository->findLimitIdsByClassAndUser($event->classId, $user->id)
            );
            $own = ActivityLimit::own($event->oldName, $userLimits, $counted);
            if ($own !== null) {
                $this->limitRepository->rename($own, $event->newName);
            }
        }
    }

    /** @param array<int, array<string, mixed>> $userLimits */
    private function totalIsNamed(string $name, array $userLimits): bool
    {
        foreach ($userLimits as $limit) {
            if (!empty($limit['is_total']) && $limit['name'] === $name) {
                return true;
            }
        }
        return false;
    }
}
