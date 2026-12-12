<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Service\ActivityLimit;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /activities: the activities with their patterns and every time limit of every child, with whether the activity counts against it. */
class ActivitiesReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ClassRepositoryInterface $classes,
        private readonly ClassificationRepositoryInterface $classifications,
        private readonly ClassLimitMappingRepositoryInterface $mappings,
        private readonly ConfigRepositoryInterface $config
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $users = $this->users->findAll();
        $limits = $this->config->findAllLimitConfigsForUsers(
            array_map(static fn (User $user): string => $user->id, $users)
        );
        $patterns = $this->classifications->findAllGroupedByClassId();

        $activities = [];
        foreach ($this->classes->findAll() as $class) {
            $activities[] = [
                'id' => $class->id,
                'name' => $class->name,
                'patterns' => array_map(static fn (Classification $pattern): array => [
                    'id' => $pattern->id,
                    'kind' => $pattern->kind,
                    'regex' => $pattern->regex,
                    'priority' => $pattern->priority,
                    'usable' => $pattern->isUsable(),
                ], $patterns[$class->id] ?? []),
                'limits' => $this->limits($class->id, $class->name, $users, $limits),
            ];
        }
        return ['activities' => $activities];
    }

    /**
     * @param User[] $users
     * @param array<string, array<int, array<string, mixed>>> $limits
     * @return list<array{limit_id: int, child: string, name: string, minutes_day: ?int, counted: bool, own: bool}>
     */
    private function limits(int $classId, string $className, array $users, array $limits): array
    {
        $counted = array_map('intval', $this->mappings->findLimitIdsByClass($classId));
        $result = [];
        foreach ($users as $user) {
            $userLimits = $limits[$user->id] ?? [];
            foreach (ActivityLimit::entries($className, $userLimits, $counted) as $entry) {
                $limit = $userLimits[$entry['limit_id']];
                $minutes = $limit['minutes_day'] ?? null;
                $result[] = [
                    'limit_id' => $entry['limit_id'],
                    'child' => $user->id,
                    'name' => $limit['name'],
                    'minutes_day' => $minutes === null ? null : (int) $minutes,
                    'counted' => $entry['counted'],
                    'own' => $entry['own'],
                ];
            }
        }
        return $result;
    }
}
