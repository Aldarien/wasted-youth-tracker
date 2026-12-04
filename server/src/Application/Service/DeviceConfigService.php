<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;

/**
 * What GET /v1/config serves for one Windows account, and the version of it that POST /v1/rx
 * repeats, so a client fetches the configuration as soon as it changed (docs/api/v1.md 4.2).
 */
final class DeviceConfigService
{
    public function __construct(
        private readonly ClientConfigService $clientConfigService,
        private readonly LimitRepositoryInterface $limits
    ) {
    }

    /**
     * Only a tracked account gets its child's overrides; unassigned and untracked accounts get
     * the global (device-level) values. Everything of the response except `server_time` and
     * `settings_version`.
     *
     * @return array<string, mixed>
     */
    public function forAccount(DeviceAccount $account): array
    {
        $userId = $account->isTracked() ? $account->userId : null;
        $client = $this->clientConfigService->getClientSettings($userId);
        $accountState = ['status' => $userId !== null ? 'mapped' : $account->effectiveMode()];
        if ($account->isUnassigned()) {
            // Until a parent decides, the client enforces this daily allowance itself.
            $accountState['default_limit'] = [
                'daily_seconds' => $this->clientConfigService->getUnassignedDailySeconds(),
            ];
        }
        return [
            'account' => $accountState,
            'settings' => $client['settings'],
            'ignore_processes' => $client['ignore_processes'],
            'watch_processes' => $client['watch_processes'],
            'access' => $this->clientConfigService->getAccess($userId),
            // total_limit_id: the limit that means "no time left today"; time_up and on_return act on it.
            'enforcement' => $this->clientConfigService->getEnforcement($userId) + [
                'total_limit_id' => $userId !== null ? $this->limits->findTotalLimitForUser($userId)?->id : null,
            ],
        ];
    }

    /**
     * Changes exactly when the configuration does. The process lists come from the database in no
     * particular order, so they are sorted first.
     *
     * @param array<string, mixed> $config as returned by forAccount()
     */
    public static function version(array $config): string
    {
        sort($config['ignore_processes']);
        usort($config['watch_processes'], static fn (array $a, array $b): int
            => [$a['process'], $a['title']] <=> [$b['process'], $b['title']]);
        return substr(hash('sha256', json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 16);
    }
}
