<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\DashboardQueryService;
use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Service\OverviewAttention;
use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /overview: the start page of the console as data. */
class OverviewReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DashboardQueryService $dashboard,
        private readonly DeviceListQuery $deviceList,
        private readonly Clock $clock
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $users = $this->users->findAll();
        $view = $this->dashboard->getView($users);
        $now = $this->clock->now();

        $children = [];
        foreach ($users as $user) {
            $children[] = ['id' => $user->id] + ChildStatusData::from($view->children[$user->id]);
        }

        return [
            'date' => $now->format('Y-m-d'),
            'time_zone' => $now->getTimezone()->getName(),
            'children' => $children,
            'attention' => $this->attention($users, $view),
        ];
    }

    /**
     * The "Needs attention" section of index.twig, in its order.
     *
     * @param User[] $users
     * @return list<array<string, mixed>>
     */
    private function attention(array $users, DashboardView $view): array
    {
        $items = OverviewAttention::from($users, $view);
        foreach ($this->deviceList->unassignedAccounts($this->deviceList->devices()) as $unassigned) {
            $account = AccountData::from($unassigned);
            $items[] = [
                'type' => 'unassigned_account',
                'account_id' => $account['account_id'],
                'name' => $account['name'],
                'device' => $account['device'],
            ];
        }
        return $items;
    }
}
