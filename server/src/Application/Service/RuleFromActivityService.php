<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\RuleFromActivityServiceInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;

class RuleFromActivityService implements RuleFromActivityServiceInterface
{
    public function __construct(
        private readonly ClassManagementServiceInterface $classManagementService,
        private readonly ClassificationManagementServiceInterface $classificationManagementService,
        private readonly MappingManagementServiceInterface $mappingManagementService,
        private readonly LimitManagementServiceInterface $limitManagementService,
        private readonly ClassRepositoryInterface $classRepository,
        private readonly LimitRepositoryInterface $limitRepository
    ) {
    }

    /**
     * Create a new app group and a window-title rule that matches the given title exactly.
     * If a limit ID is provided, the new group is also mapped to that budget.
     */
    public function createRuleFromTitle(string $className, int $priority, string $title, ?int $limitId = null): int
    {
        return $this->createRuleFromPattern($className, $priority, preg_quote($title, '/'), $limitId);
    }

    public function createRuleFromPattern(string $className, int $priority, string $regex, ?int $limitId = null): int
    {
        $classId = $this->classManagementService->addClass($className);
        $this->classificationManagementService->addClassification($classId, $priority, $regex);
        if ($limitId !== null) {
            $this->mappingManagementService->ensureMapping($classId, $limitId);
        }
        return $classId;
    }

    public function blockTitle(string $userId, string $title): int
    {
        $classId = $this->getOrCreateClass('Blocked');
        $this->classificationManagementService->addClassification(
            $classId,
            10,
            '.*' . preg_quote($title, '/') . '.*'
        );
        $limitId = $this->getOrCreateLimit($userId, 'Blocked');
        $this->limitManagementService->setLimitConfig($userId, $limitId, 'minutes_day', '0');
        $this->mappingManagementService->ensureMapping($classId, $limitId);
        return $classId;
    }

    private function getOrCreateClass(string $name): int
    {
        foreach ($this->classRepository->findAll() as $class) {
            if ($class->name === $name) {
                return $class->id;
            }
        }
        return $this->classManagementService->addClass($name);
    }

    private function getOrCreateLimit(string $userId, string $name): int
    {
        foreach ($this->limitRepository->findByUser($userId) as $limit) {
            if ($limit->name === $name) {
                return $limit->id;
            }
        }
        return $this->limitManagementService->addLimit($userId, $name);
    }
}
