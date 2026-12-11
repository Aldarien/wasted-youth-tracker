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
        $user = $this->users->findById($id);
        // The database ignores case; the console's page does not.
        if ($user === null || $user->id !== $id) {
            return null;
        }
        $userConfig = $this->config->getUserConfig($id);
        ksort($userConfig, SORT_STRING);

        return [
            'id' => $id,
            'status' => ChildStatusData::from($this->dashboard->getView([$user])->children[$id]),
            'limits' => $this->limits($id),
            'settings' => self::settings($userConfig),
            'access' => AccessScopeData::from($this->clientConfig->accessScope($id)),
            'accounts' => $this->accounts($id),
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
                'settings' => self::settings($settings),
            ];
        }
        return $limits;
    }

    /**
     * @param array<array-key, mixed> $config key => value
     * @return list<array{key: string, value: string}>
     */
    private static function settings(array $config): array
    {
        $settings = [];
        foreach ($config as $key => $value) {
            $settings[] = ['key' => (string) $key, 'value' => (string) $value];
        }
        return $settings;
    }

    /** @return list<array<string, mixed>> the Windows accounts given to this child */
    private function accounts(string $id): array
    {
        $accounts = [];
        foreach ($this->deviceList->devices() as $device) {
            foreach ($device['accounts'] as $account) {
                if ($account['childId'] === $id) {
                    $accounts[] = AccountData::from($account + ['deviceName' => $device['name']]);
                }
            }
        }
        return $accounts;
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
