<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Action\V1\RxSample;
use Zieren\WYT\Application\ValueObject\RxBatchResult;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface;
use Zieren\WYT\Domain\Repository\BatchKeyStoreInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Domain\ValueObject\ClassificationResult;

/**
 * Records a /v1/rx batch of timestamped samples exactly once (docs/api/v1.md section 4.3).
 *
 * The idempotency key and every sample are written in one transaction, so a failure leaves
 * nothing behind and the client may retry with the same key; once committed, a replay of the
 * key records nothing and just reports the current limits.
 */
class RxBatchService
{
    /** Keys outlive the oldest accepted sample, so a replay can never record its samples again. */
    public const KEY_RETENTION_MARGIN_SECONDS = 86400;

    public function __construct(
        private readonly Clock $clock,
        private readonly RxService $rxService,
        private readonly RecordActivityService $recordActivityService,
        private readonly ActivityRecordRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly BatchKeyStoreInterface $keys,
        private readonly TransactionManagerInterface $transactionManager,
        private readonly int $maxAgeSeconds
    ) {
    }

    /**
     * @param RxSample[] $samples ascending by ts, already checked against the skew and age limits
     */
    public function process(
        int $deviceId,
        string $idempotencyKey,
        string $userId,
        string $lastError,
        array $samples
    ): RxBatchResult {
        $now = $this->clock->now()->getTimestamp();
        /** @var array{int, int, ClassificationResult[]}|null $recorded */
        $recorded = $this->transactionManager->run(function () use ($deviceId, $idempotencyKey, $userId, $lastError, $samples, $now): ?array {
            $expiresAt = $now + $this->maxAgeSeconds + self::KEY_RETENTION_MARGIN_SECONDS;
            if (!$this->keys->claim($deviceId, $idempotencyKey, $expiresAt, $now)) {
                return null;
            }
            if ($lastError !== '') {
                $this->userRepository->updateLastError($userId, $lastError);
            }

            // Samples that end before what is already recorded (the live client got there first)
            // would corrupt the sequence chain, so they are skipped rather than merged.
            $latest = $this->activityRepository->getLatestTimestamp($userId);
            $accepted = 0;
            $classifications = [];
            foreach ($samples as $i => $sample) {
                $isLast = $i === count($samples) - 1;
                if ($latest !== null && $sample->ts < $latest) {
                    if ($isLast) {
                        $classifications = [];
                    }
                    continue;
                }
                $result = $this->recordActivityService->recordAt(
                    $sample->ts,
                    $userId,
                    '',
                    $sample->titles,
                    $sample->hostnames,
                    $deviceId,
                    $sample->sources
                );
                $latest = $sample->ts;
                $accepted++;
                if ($isLast) {
                    $classifications = $result;
                }
            }
            return [$accepted, count($samples) - $accepted, $classifications];
        });

        if ($recorded === null) {
            return new RxBatchResult($this->rxService->snapshot($userId), 0, 0, true);
        }
        [$accepted, $skipped, $classifications] = $recorded;
        return new RxBatchResult($this->rxService->snapshot($userId, $classifications), $accepted, $skipped, false);
    }
}
