<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * GET /v1/config, see docs/api/v1.md section 4.2.
 */
class GetConfigV1Action
{
    public function __construct(
        private readonly ClientConfigService $clientConfigService,
        private readonly Clock $clock,
        private readonly DeviceAccountService $accounts,
        private readonly ?LimitRepositoryInterface $limits = null
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $sid = $request->getQueryParams()['sid'] ?? '';
        if (!is_string($sid) || trim($sid) === '' || strlen(trim($sid)) > RxV1Request::MAX_SID_BYTES) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Query parameter sid is required.',
                ['fields' => ['sid']]
            );
        }

        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('GET /v1/config must run behind DeviceAuthMiddleware.');
        }
        // The child comes from (device, SID). Only a tracked account gets that child's overrides;
        // unassigned and untracked accounts get the global (device-level) values. The name is not
        // sent here, so a blank one leaves the stored display name alone.
        $account = $this->accounts->resolve($device, trim($sid), '');
        $tracked = $account->isTracked() && $account->userId !== null;
        $client = $this->clientConfigService->getClientSettings($tracked ? $account->userId : null);
        $accountState = ['status' => $tracked ? 'mapped' : $account->effectiveMode()];
        if ($account->isUnassigned()) {
            // Until a parent decides, the client enforces this daily allowance itself.
            $accountState['default_limit'] = [
                'daily_seconds' => $this->clientConfigService->getUnassignedDailySeconds(),
            ];
        }
        $payload = [
            'server_time' => $this->clock->now()->getTimestamp(),
            'account' => $accountState,
            'settings' => $client['settings'],
            'ignore_processes' => $client['ignore_processes'],
            'watch_processes' => $client['watch_processes'],
            'access' => $this->clientConfigService->getAccess($tracked ? $account->userId : null),
            // total_limit_id: the limit that means "no time left today"; time_up and on_return act on it.
            'enforcement' => $this->clientConfigService->getEnforcement($tracked ? $account->userId : null) + [
                'total_limit_id' => $tracked && $account->userId !== null
                    ? $this->limits?->findTotalLimitForUser($account->userId)?->id
                    : null,
            ],
        ];
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
