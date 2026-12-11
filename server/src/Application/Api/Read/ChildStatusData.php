<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\ViewModel\BudgetStatusView;
use Zieren\WYT\Application\ViewModel\ChildStatusView;

/** What a child is doing now and the time left in each limit. The caller adds the child's id. */
final class ChildStatusData
{
    /** @return array<string, mixed> */
    public static function from(ChildStatusView $status): array
    {
        return [
            'last_seen_at' => $status->lastSeenAt,
            'live' => $status->isLive,
            'now' => $status->isLive
                ? ['title' => $status->nowTitle, 'class' => $status->nowClass, 'site' => $status->nowSite]
                : null,
            'client_error' => $status->unackedError,
            'limits' => array_values(array_map(
                static fn (BudgetStatusView $budget): array => [
                    'limit_id' => $budget->limitId,
                    'name' => $budget->name,
                    'remaining_seconds' => $budget->remainingSeconds,
                    'locked' => $budget->locked,
                    'unlimited' => $budget->noLimit,
                    'opens_at' => $budget->opensAt,
                ],
                $status->budgets
            )),
        ];
    }
}
