<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Domain\Service\ClassificationService;
use Zieren\WYT\Domain\ValueObject\ClassificationResult;
use Zieren\WYT\Domain\ValueObject\WindowSource;

class RecordActivityService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ClassificationService $classificationService,
        private readonly ActivityRecordRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly TransactionManagerInterface $transactionManager
    ) {
    }

    /**
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     * @param array<int, WindowSource> $sources by window, as $titles
     * @return ClassificationResult[]
     */
    public function execute(string $userId, string $lastError, array $titles, array $hostnames = [], ?int $deviceId = null, array $sources = []): array
    {
        return $this->transactionManager->run(
            fn (): array => $this->executeWithinTransaction(
                $userId,
                $lastError,
                $titles,
                $hostnames,
                $this->clock->now()->getTimestamp(),
                $deviceId,
                $sources
            )
        );
    }

    /**
     * Records one sample taken at $ts. The caller owns the transaction (transactions do not nest),
     * so a whole batch commits or rolls back together. Samples must arrive in ascending $ts order.
     *
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     * @param array<int, WindowSource> $sources by window, as $titles
     * @return ClassificationResult[]
     */
    public function recordAt(int $ts, string $userId, string $lastError, array $titles, array $hostnames = [], ?int $deviceId = null, array $sources = []): array
    {
        return $this->executeWithinTransaction($userId, $lastError, $titles, $hostnames, $ts, $deviceId, $sources);
    }

    /**
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     * @param array<int, WindowSource> $sources by window, as $titles
     * @return ClassificationResult[]
     */
    private function executeWithinTransaction(string $userId, string $lastError, array $titles, array $hostnames, int $ts, ?int $deviceId, array $sources): array
    {
        if ($lastError) {
            $this->userRepository->updateLastError($userId, $lastError);
        }

        $titles = array_map(fn ($t) => mb_strcut($t, 0, 256, 'UTF-8'), $titles);
        $hostnames = array_pad(array_map(fn ($h) => $h === null ? null : mb_strcut($h, 0, 256, 'UTF-8'), $hostnames), count($titles), null);

        if (!$titles) {
            $titles = [''];
            $hostnames = [null];
            $sources = [];
            $classifications = [new ClassificationResult(Defaults::DEFAULT_CLASS_ID, [])];
            $isPseudo = true;
        } else {
            $isPseudo = false;
            $classifications = $this->classificationService->classify($userId, $titles, $hostnames);
            foreach ($titles as $i => $title) {
                if (!$title) {
                    $titles[$i] = '(no title)';
                }
            }
        }

        $classificationsMap = [];
        $newTitles = [];
        $newHostnames = [];
        foreach ($classifications as $i => $classification) {
            $title = $titles[$i];
            $hostname = $hostnames[$i] ?? null;
            $titleLowerCase = strtolower($title);
            $classificationsMap[$titleLowerCase] = [
                'class_id' => $classification->classId,
                'title' => $title,
                'hostname' => $hostname,
                'source' => $sources[$i] ?? null,
            ];
            $newTitles[$titleLowerCase] = $title;
            $newHostnames[$titleLowerCase] = $hostname;
        }

        $seq = ($this->activityRepository->getMaxSequence($userId) ?? -1) + 1;
        $previousSeq = $seq - 1;

        $maxInterval = $this->getMaxInterval($userId);
        $recent = $this->activityRepository->findRecentByTitles(
            $userId,
            $previousSeq,
            $ts - $maxInterval,
            $titles
        );
        if ($recent) {
            $records = [];
            foreach ($recent as $row) {
                $title = $row['title'];
                $titleLowerCase = strtolower($title);
                $records[] = new ActivityRecord(
                    $userId,
                    $seq,
                    $row['from_ts'],
                    $ts,
                    $classificationsMap[$titleLowerCase]['class_id'],
                    $title,
                    $classificationsMap[$titleLowerCase]['hostname'],
                    $deviceId,
                    $classificationsMap[$titleLowerCase]['source']
                );
                unset($newTitles[$titleLowerCase], $newHostnames[$titleLowerCase]);
            }
            $this->activityRepository->saveBatch($records);
        }

        $this->activityRepository->concludePreviousRecords($userId, $previousSeq, $ts, $ts - $maxInterval);

        if ($newTitles) {
            $records = [];
            foreach ($newTitles as $titleLowerCase => $title) {
                $classId = $titleLowerCase === ''
                    ? Defaults::DEFAULT_CLASS_ID
                    : $classificationsMap[$titleLowerCase]['class_id'];
                $records[] = new ActivityRecord($userId, $seq, $ts, $ts, $classId, $title, $newHostnames[$titleLowerCase] ?? null, $deviceId, $classificationsMap[$titleLowerCase]['source'] ?? null);
            }
            $this->activityRepository->saveBatch($records);
        }

        return $isPseudo ? [] : $classifications;
    }

    private function getMaxInterval(string $userId): int
    {
        return ($this->configRepository->getClientInt($userId, 'sample_interval_seconds') ?? 15) + 30;
    }
}
