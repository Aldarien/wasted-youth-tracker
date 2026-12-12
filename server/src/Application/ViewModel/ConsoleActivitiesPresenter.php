<?php

namespace Zieren\WYT\Application\ViewModel;

use Zieren\WYT\Application\Service\ActivityLimit;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\User;

/**
 * The switches of the Activities tab: for every activity one entry per limit of every child, on or off, and the daily
 * minutes of the activity's own limit. From the answer of ParentApi::activities(), or (without the API, as AdminViewTest
 * builds the page) from the rows AdminViewService read, through the same ActivityLimit rule. Pure.
 */
final class ConsoleActivitiesPresenter
{
    /**
     * @param array<string, mixed> $answer the answer of ParentApi::activities()
     * @param User[] $users
     * @return array{activityLimits: array<int, list<array<string, mixed>>>, activityMinutes: array<int, array<string, ?string>>, activityLocked: array<int, list<int>>}
     */
    public function activities(array $answer, array $users): array
    {
        $rows = [];
        foreach ($answer['activities'] as $activity) {
            $rows[$activity['id']] = $activity['limits'];
        }
        return $this->build($rows, $users);
    }

    /**
     * @param array<int, string> $classNames class id => name
     * @param User[] $users
     * @param array<string, array<int, array<string, mixed>>> $limits child id => limit id => config (name, minutes_day, ...)
     * @param array<int, list<int>> $mappings class id => ids of the limits it counts against
     * @return array{activityLimits: array<int, list<array<string, mixed>>>, activityMinutes: array<int, array<string, ?string>>, activityLocked: array<int, list<int>>}
     */
    public function fromRows(array $classNames, array $users, array $limits, array $mappings): array
    {
        $rows = [];
        foreach ($classNames as $classId => $name) {
            $rows[$classId] = [];
            foreach ($users as $user) {
                $userLimits = $limits[$user->id] ?? [];
                foreach (ActivityLimit::entries($name, $userLimits, $mappings[$classId] ?? []) as $entry) {
                    $minutes = $userLimits[$entry['limit_id']]['minutes_day'] ?? null;
                    $rows[$classId][] = $entry + [
                        'child' => $user->id,
                        'name' => $userLimits[$entry['limit_id']]['name'],
                        'minutes_day' => $minutes === null ? null : (int) $minutes,
                    ];
                }
            }
        }
        return $this->build($rows, $users);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $rows class id => limits of every child (the API's entries)
     * @param User[] $users
     * @return array{activityLimits: array<int, list<array<string, mixed>>>, activityMinutes: array<int, array<string, ?string>>, activityLocked: array<int, list<int>>}
     */
    private function build(array $rows, array $users): array
    {
        $totals = [];
        foreach ($users as $user) {
            $totals[$user->id] = $user->totalLimitId;
        }
        $limits = [];
        $minutes = [];
        $locked = [];
        foreach ($rows as $classId => $entries) {
            $limits[$classId] = [];
            $locked[$classId] = [];
            foreach ($users as $user) {
                $minutes[$classId][$user->id] = null;
            }
            foreach ($entries as $entry) {
                $limits[$classId][] = [
                    'child' => $entry['child'],
                    'limitId' => $entry['limit_id'],
                    'name' => $entry['name'],
                    'counted' => $entry['counted'],
                    'isTotal' => $entry['limit_id'] === ($totals[$entry['child']] ?? null),
                ];
                // The Total limit always counts everything not sorted into an activity: its switch on the Default activity cannot be turned off.
                if ($classId === Defaults::DEFAULT_CLASS_ID && $entry['counted'] && $entry['limit_id'] === ($totals[$entry['child']] ?? null)) {
                    $locked[$classId][] = $entry['limit_id'];
                }
                if ($entry['own'] && $entry['minutes_day'] !== null) {
                    $minutes[$classId][$entry['child']] = (string) $entry['minutes_day'];
                }
            }
        }
        return ['activityLimits' => $limits, 'activityMinutes' => $minutes, 'activityLocked' => $locked];
    }
}
