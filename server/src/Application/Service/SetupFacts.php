<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Entity\User;

/** How far the first-run setup is: the first child, its Total limit and the daily minutes of that limit. */
final class SetupFacts
{
    /**
     * @param User[] $users in the order of the console
     * @param array<string, array<int, array<string, mixed>>> $limits child id => limit id => config (minutes_day, ...)
     * @return array{first_child: array{id: string, total_limit_id: ?int, daily_minutes: ?int}|null}
     */
    public static function of(array $users, array $limits): array
    {
        $first = $users[0] ?? null;
        if ($first === null) {
            return ['first_child' => null];
        }
        $minutes = $first->totalLimitId === null ? null : ($limits[$first->id][$first->totalLimitId]['minutes_day'] ?? null);
        return ['first_child' => [
            'id' => $first->id,
            'total_limit_id' => $first->totalLimitId,
            'daily_minutes' => $minutes === null ? null : (int) $minutes,
        ]];
    }
}
