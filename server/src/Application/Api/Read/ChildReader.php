<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\ActivityHistoryService;
use Zieren\WYT\Application\Query\DashboardQueryService;
use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /children/{id}: the page of one child as data. */
class ChildReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DashboardQueryService $dashboard,
        private readonly ConfigRepositoryInterface $config,
        private readonly ClientConfigService $clientConfig,
        private readonly DeviceListQuery $deviceList,
        private readonly ActivityHistoryService $history
    ) {
    }

    /** @return array<string, mixed>|null null when there is no such child */
    public function read(string $id, int $historyPage): ?array
    {
        // Compared here, not by the database: the id is raw bytes from the address, and the
        // database ignores case while the console's page does not.
        $user = null;
        foreach ($this->users->findAll() as $candidate) {
            if ($candidate->id === $id) {
                $user = $candidate;
                break;
            }
        }
        if ($user === null) {
            return null;
        }
        $userConfig = $this->config->getUserConfig($id);
        ksort($userConfig, SORT_STRING);

        return [
            'id' => $id,
            'status' => ChildStatusData::from($this->dashboard->getView([$user])->children[$id]),
            'limits' => $this->limits($id),
            'settings' => SettingsData::from($userConfig),
            'access' => AccessScopeData::from($this->clientConfig->accessScope($id)),
            'accounts' => array_map(
                AccountData::from(...),
                $this->deviceList->childAccounts($this->deviceList->devices(), $id)
            ),
            'history' => $this->history($id, $historyPage),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function limits(string $id): array
    {
        $limits = [];
        foreach ($this->config->findAllLimitConfigsForUsers([$id])[$id] ?? [] as $limitId => $limit) {
            $settings = $limit;
            unset($settings['name'], $settings['is_total']);
            $limits[] = [
                'limit_id' => $limitId,
                'name' => $limit['name'],
                'is_total' => $limit['is_total'],
                'settings' => SettingsData::from($settings),
            ];
        }
        return $limits;
    }

    /** @return array<string, mixed> */
    private function history(string $id, int $page): array
    {
        $history = $this->history->page($id, $page);
        $days = [];
        foreach ($history['days'] as $date => $entries) {
            $days[] = [
                'date' => $date,
                'entries' => array_map(static function (array $entry): array {
                    // The page's formatted time and duration; the API gives the instants.
                    unset($entry['time'], $entry['duration']);
                    return $entry;
                }, $entries),
            ];
        }
        return ['page' => $history['page'], 'has_older' => $history['hasOlder'], 'days' => $days];
    }
}
