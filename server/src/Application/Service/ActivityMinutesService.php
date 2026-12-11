<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** Gives a child daily minutes for an activity through the activity's own ordinary limit. */
class ActivityMinutesService
{
    private const OWN_KEYS = ['name', 'is_total', 'minutes_day'];

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ClassRepositoryInterface $classes,
        private readonly ConfigRepositoryInterface $config,
        private readonly ClassLimitMappingRepositoryInterface $mappingRepository,
        private readonly LimitManagementServiceInterface $limits,
        private readonly MappingManagementServiceInterface $mappings,
        private readonly TransactionManagerInterface $transactions
    ) {
    }

    /** @param ?int $minutes null removes the activity's own limit */
    public function set(string $userId, int $classId, ?int $minutes): void
    {
        $this->transactions->run(function () use ($userId, $classId, $minutes): void {
            $this->apply($userId, $classId, $minutes);
        });
    }

    private function apply(string $userId, int $classId, ?int $minutes): void
    {
        if ($minutes !== null && $minutes < 0) {
            throw new InvalidArgumentException('Minutes must be zero or positive.');
        }
        if ($classId === Defaults::DEFAULT_CLASS_ID) {
            throw new InvalidArgumentException('"' . Defaults::DEFAULT_CLASS_NAME . '" has no limit of its own.');
        }
        if ($this->users->findById($userId) === null) {
            throw new InvalidArgumentException('Unknown child.');
        }
        $class = $this->classes->findById($classId);
        if ($class === null) {
            throw new InvalidArgumentException('Unknown activity.');
        }
        $userLimits = $this->config->findAllLimitConfigsForUsers([$userId])[$userId] ?? [];
        foreach ($userLimits as $limit) {
            if (!empty($limit['is_total']) && $limit['name'] === $class->name) {
                throw new InvalidArgumentException("The Total limit is not an activity's limit; rename the activity first.");
            }
        }
        $counted = array_map('intval', $this->mappingRepository->findLimitIdsByClassAndUser($classId, $userId));
        $own = ActivityLimit::own($class->name, $userLimits, $counted);

        if ($minutes === null) {
            $this->clear($userId, $classId, $own, $userLimits);
            return;
        }
        if ($own === null) {
            $own = ActivityLimit::named($class->name, $userLimits) ?? $this->limits->addLimit($userId, $class->name);
            $this->mappings->addMapping($classId, $own);
        }
        $this->limits->setLimitConfig($userId, $own, 'minutes_day', (string) $minutes);
    }

    /** @param array<int, array<string, mixed>> $userLimits */
    private function clear(string $userId, int $classId, ?int $own, array $userLimits): void
    {
        // No own limit, or one without daily minutes: an untouched box changes nothing.
        if ($own === null || !isset($userLimits[$own]['minutes_day'])) {
            return;
        }
        if (array_diff(array_keys($userLimits[$own]), self::OWN_KEYS) !== []) {
            throw new InvalidArgumentException("Not removed: this limit has other settings, edit it on the child's page.");
        }
        foreach ($this->classes->findAll() as $other) {
            if ($other->id !== $classId && in_array($own, $this->mappingRepository->findLimitIdsByClass($other->id), true)) {
                throw new InvalidArgumentException(
                    "Not removed: this limit counts another activity too, edit it on the child's page."
                );
            }
        }
        $this->limits->removeLimit($userId, $own);
    }
}
