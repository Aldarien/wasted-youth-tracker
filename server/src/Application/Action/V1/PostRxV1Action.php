<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\EvaluateAlertsCommand;
use Zieren\WYT\Application\Service\ClientUpdateService;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Application\Service\DeviceConfigService;
use Zieren\WYT\Application\Service\RxBatchService;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/**
 * POST /v1/rx, see docs/api/v1.md section 4.3.
 */
class PostRxV1Action
{
    /** A client clock may run this far ahead of the server before a batch is rejected. */
    public const DEFAULT_MAX_SKEW_SECONDS = 120;
    /** Oldest sample a batch may carry (three days offline). */
    public const DEFAULT_MAX_AGE_SECONDS = 259200;

    public function __construct(
        private readonly RxService $rxService,
        private readonly Clock $clock,
        private readonly DeviceAccountService $accounts,
        private readonly RxBatchService $batches,
        private readonly DeviceConfigService $deviceConfig,
        private readonly int $maxSkewSeconds = self::DEFAULT_MAX_SKEW_SECONDS,
        private readonly int $maxAgeSeconds = self::DEFAULT_MAX_AGE_SECONDS,
        private readonly ?CommandBus $commandBus = null,
        private readonly ?ClientUpdateService $updates = null
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (string) $request->getBody();
        if (strlen($body) > RxV1Request::MAX_BODY_BYTES) {
            return ApiError::response($response, 413, 'payload_too_large', 'Request body exceeds 256 KiB.');
        }

        $parsed = RxV1Request::parse($body);
        if (is_array($parsed)) {
            return ApiError::response(
                $response,
                400,
                'invalid_request',
                'Request body is invalid.',
                ['fields' => $parsed]
            );
        }

        $serverTime = $this->clock->now()->getTimestamp();
        if ($parsed->isBatch() && ($rejection = $this->checkClock($response, $parsed, $serverTime)) !== null) {
            return $rejection;
        }

        // The child comes from (authenticated device, reported SID) via the parent-edited account
        // mapping. Tracked: recorded for that child. Untracked and unassigned: nothing recorded and
        // no limits (an unassigned account is waiting for a parent, see DeviceAccountService).
        $device = $this->device($request);
        $account = $this->accounts->resolve($device, $parsed->sid, $parsed->accountName);
        $batch = null;
        if ($account->isTracked() && $account->userId !== null) {
            if ($parsed->isBatch()) {
                $outcome = $this->batches->process(
                    (int) $device->id,
                    (string) $parsed->idempotencyKey,
                    $account->userId,
                    $parsed->lastError,
                    $parsed->samples
                );
                $result = $outcome->result;
                $batch = ['id' => $parsed->idempotencyKey, 'accepted' => $outcome->accepted,
                    'skipped' => $outcome->skipped, 'duplicate' => $outcome->duplicate];
                $windowCount = $outcome->duplicate ? 0 : count($parsed->titles);
            } else {
                $result = $this->rxService->process(
                    $account->userId,
                    $parsed->lastError,
                    $parsed->titles,
                    $parsed->hostnames,
                    (int) $device->id,
                    $parsed->sources
                );
                $windowCount = count($parsed->titles);
            }
            $payload = RxV1Response::toArray($result, $serverTime, $windowCount);
            // Alerts are recorded here, never emailed: the handler swallows its own failures.
            $this->commandBus?->dispatch(new EvaluateAlertsCommand($account->userId, $result));
        } else {
            $payload = RxV1Response::withoutChild(
                $account->isUntracked() ? 'untracked' : 'unassigned',
                $serverTime,
                count($parsed->titles)
            );
            if ($parsed->isBatch()) {
                $batch = ['id' => $parsed->idempotencyKey, 'accepted' => 0,
                    'skipped' => count($parsed->samples), 'duplicate' => false];
            }
        }
        if ($batch !== null) {
            $payload['batch'] = $batch;
        }
        // Differs from the one of the last GET /v1/config when the client should fetch it again.
        $payload['settings_version'] = DeviceConfigService::version($this->deviceConfig->forAccount($account));
        // An update a parent approved for this PC (docs/api/v1.md section 4.6).
        $running = trim($request->getHeaderLine(DeviceAuthMiddleware::HEADER_VERSION));
        $update = $this->updates?->approvedPackage($device, $running === '' ? null : $running);
        if ($update !== null) {
            $payload['update'] = ['version' => $update->version, 'size' => $update->size, 'sha256' => $update->sha256];
        }
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * Rejects the whole batch when a sample claims a time in the future (beyond the allowed skew)
     * or older than the retention of idempotency keys.
     */
    private function checkClock(ResponseInterface $response, RxV1Request $parsed, int $serverTime): ?ResponseInterface
    {
        foreach ($parsed->samples as $i => $sample) {
            if ($sample->ts > $serverTime + $this->maxSkewSeconds) {
                return ApiError::response($response, 400, 'clock_skew', 'Sample timestamp is ahead of the server clock.', [
                    'server_time' => $serverTime,
                    'max_skew_seconds' => $this->maxSkewSeconds,
                    'field' => "samples[$i].ts",
                ]);
            }
            if ($sample->ts < $serverTime - $this->maxAgeSeconds) {
                return ApiError::response($response, 400, 'sample_too_old', 'Sample timestamp is older than the server accepts.', [
                    'server_time' => $serverTime,
                    'max_age_seconds' => $this->maxAgeSeconds,
                    'field' => "samples[$i].ts",
                ]);
            }
        }
        return null;
    }

    private function device(ServerRequestInterface $request): Device
    {
        $device = $request->getAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE);
        if (!$device instanceof Device) {
            throw new \LogicException('POST /v1/rx must run behind DeviceAuthMiddleware.');
        }
        return $device;
    }
}
