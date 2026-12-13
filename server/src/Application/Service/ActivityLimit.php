<?php

namespace Zieren\WYT\Application\Service;

/** Decides which of a child's ordinary limits is an activity's own: same name, not the Total. */
final class ActivityLimit
{
    /**
     * The lowest id that is not the Total, has the activity's name and counts the activity.
     *
     * @param array<int, array<string, mixed>> $userLimits limit id => name, is_total, config keys
     * @param int[] $countedLimitIds
     */
    public static function own(string $activityName, array $userLimits, array $countedLimitIds): ?int
    {
        return self::lowest($activityName, $userLimits, $countedLimitIds);
    }

    /**
     * Every limit of one child, in the order given, with whether it counts the activity and whether it is the
     * activity's own. The one place that says which is which.
     *
     * @param array<int, array<string, mixed>> $userLimits
     * @param int[] $countedLimitIds
     * @return list<array{limit_id: int, counted: bool, own: bool}>
     */
    public static function entries(string $activityName, array $userLimits, array $countedLimitIds): array
    {
        $own = self::own($activityName, $userLimits, $countedLimitIds);
        $entries = [];
        foreach (array_keys($userLimits) as $limitId) {
            $limitId = (int) $limitId;
            $entries[] = [
                'limit_id' => $limitId,
                'counted' => in_array($limitId, $countedLimitIds, true),
                'own' => $limitId === $own,
            ];
        }
        return $entries;
    }

    /**
     * The same as own(), whether or not the limit counts the activity.
     *
     * @param array<int, array<string, mixed>> $userLimits
     */
    public static function named(string $activityName, array $userLimits): ?int
    {
        return self::lowest($activityName, $userLimits, null);
    }

    /**
     * @param array<int, array<string, mixed>> $userLimits
     * @param int[]|null $countedLimitIds null accepts every limit
     */
    private static function lowest(string $activityName, array $userLimits, ?array $countedLimitIds): ?int
    {
        $found = null;
        foreach ($userLimits as $limitId => $limit) {
            $limitId = (int) $limitId;
            if (!empty($limit['is_total']) || ($limit['name'] ?? null) !== $activityName) {
                continue;
            }
            if ($countedLimitIds !== null && !in_array($limitId, $countedLimitIds, true)) {
                continue;
            }
            if ($found === null || $limitId < $found) {
                $found = $limitId;
            }
        }
        return $found;
    }
}
