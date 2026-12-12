<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Domain\Entity\User;

/**
 * What needs the parent's attention on the start page, in its order: for each child a client error and every locked
 * limit, then the first apps nobody has sorted yet (five in all, not per child). The one place that says so; the
 * unassigned Windows accounts come from the device list and are added by the caller.
 */
final class OverviewAttention
{
    private const UNCLASSIFIED = 5;

    /**
     * @param User[] $users
     * @return list<array<string, mixed>>
     */
    public static function from(array $users, DashboardView $view): array
    {
        $items = [];
        foreach ($users as $user) {
            $status = $view->children[$user->id];
            if ($status->unackedError !== '') {
                $items[] = ['type' => 'client_error', 'child' => $user->id, 'message' => $status->unackedError];
            }
            foreach ($status->budgets as $budget) {
                if ($budget->locked) {
                    $items[] = [
                        'type' => 'limit_locked',
                        'child' => $user->id,
                        'limit_id' => $budget->limitId,
                        'limit' => $budget->name,
                    ];
                }
            }
        }
        foreach (array_slice($view->unclassified, 0, self::UNCLASSIFIED) as $row) {
            $items[] = [
                'type' => 'unclassified',
                'child' => $row['user'],
                'app' => $row['app'],
                'seconds' => $row['seconds'],
            ];
        }
        return $items;
    }
}
