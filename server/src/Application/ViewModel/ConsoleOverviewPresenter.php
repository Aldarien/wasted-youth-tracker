<?php

namespace Zieren\WYT\Application\ViewModel;

use DateTimeImmutable;
use DateTimeZone;
use Zieren\WYT\Application\Service\OverviewAttention;
use Zieren\WYT\Application\Service\SetupFacts;
use Zieren\WYT\Domain\Entity\User;

/**
 * The cards of "Right now", the rows of "Needs attention" and the "Get started" wizard of the console from the answers
 * of ParentApi::overview() and setup(). The API gives facts (the last seen time as unix seconds, the child as `child`,
 * the seconds of an app); the templates read the keyed status of the view, minutes and ready rows, so this renames and
 * writes out the time. Without the API (as AdminViewTest builds the page) the same rows come from the view and the
 * limits AdminViewService read, through the same rules. Pure: no clock, no database.
 */
final class ConsoleOverviewPresenter
{
    /**
     * @param array<string, mixed> $overview the answer of ParentApi::overview()
     * @param DateTimeZone $zone the zone the last seen time is shown in (the one of the clock)
     * @return array<string, ChildStatusView> child id => status
     */
    public function children(array $overview, DateTimeZone $zone): array
    {
        $children = [];
        foreach ($overview['children'] as $child) {
            $now = $child['now'];
            $children[$child['id']] = new ChildStatusView(
                $child['last_seen_at'] === null
                    ? null
                    : (new DateTimeImmutable('@' . $child['last_seen_at']))->setTimezone($zone)->format('Y-m-d H:i:s'),
                $child['live'],
                $now['title'] ?? null,
                $now['class'] ?? null,
                $now['site'] ?? null,
                $child['client_error'],
                array_map(
                    static fn (array $limit): BudgetStatusView => new BudgetStatusView(
                        $limit['name'],
                        $limit['remaining_seconds'],
                        $limit['locked'],
                        $limit['opens_at'],
                        $limit['limit_id']
                    ),
                    $child['limits']
                ),
                $child['last_seen_at']
            );
        }
        return $children;
    }

    /**
     * The rows of Needs attention. The unassigned Windows accounts are not here: the card of the devices lists them.
     *
     * @param list<array<string, mixed>> $items the `attention` of ParentApi::overview()
     * @return list<array<string, mixed>>
     */
    public function attention(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = match ($item['type']) {
                'client_error' => ['type' => 'client_error', 'child' => $item['child'], 'error' => $item['message']],
                'limit_locked' => ['type' => 'limit_locked', 'child' => $item['child'], 'limit' => $item['limit']],
                'unclassified' => ['type' => 'unclassified', 'child' => $item['child'], 'app' => $item['app'], 'minutes' => intdiv($item['seconds'], 60)],
                default => null,
            };
        }
        return array_values(array_filter($rows));
    }

    /**
     * The steps of "Get started": a child, then the daily minutes of the Total limit of the first child.
     *
     * @param array<string, mixed> $setup the answer of ParentApi::setup()
     * @return array{needed: bool, firstChild: ?string, totalLimitId: ?int, totalLimitSet: bool}
     */
    public function wizard(array $setup): array
    {
        $first = $setup['first_child'];
        $set = $first !== null && $first['daily_minutes'] !== null;
        return [
            'needed' => !$set,
            'firstChild' => $first['id'] ?? null,
            'totalLimitId' => $first['total_limit_id'] ?? null,
            'totalLimitSet' => $set,
        ];
    }

    /**
     * The attention rows and the wizard without the API, from what AdminViewService read.
     *
     * @param User[] $users
     * @param array<string, array<int, array<string, mixed>>> $limits child id => limit id => config
     * @return array{attention: list<array<string, mixed>>, wizard: array{needed: bool, firstChild: ?string, totalLimitId: ?int, totalLimitSet: bool}}
     */
    public function fromRows(array $users, DashboardView $view, array $limits): array
    {
        return [
            'attention' => $this->attention(OverviewAttention::from($users, $view)),
            'wizard' => $this->wizard(SetupFacts::of($users, $limits)),
        ];
    }
}
