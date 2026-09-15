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
     * @return ClassificationResult[]
     */
    public function execute(string $userId, string $lastError, array $titles, array $hostnames = []): array
    {
        return $this->transactionManager->run(
            fn (): array => $this->executeWithinTransaction($userId, $lastError, $titles, $hostnames)
        );
    }

    /**
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     * @return ClassificationResult[]
     */
    private function executeWithinTransaction(string $userId, string $lastError, array $titles, array $hostnames): array
    {
        if ($lastError) {
            $this->userRepository->updateLastError($userId, $lastError);
        }

        $ts = $this->clock->now()->getTimestamp();
        $titles = array_map(fn ($t) => substr($t, 0, 256), $titles);
        $hostnames = array_pad(array_map(fn ($h) => $h === null ? null : substr($h, 0, 256), $hostnames), count($titles), null);

        if (!$titles) {
            $titles = [''];
            $hostnames = [null];
            $classifications = [new ClassificationResult(Defaults::DEFAULT_CLASS_ID, [])];
            $isPseudo = true;
        } else {
            $isPseudo = false;
            $classifications = $this->classificationService->classify($userId, $titles);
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
                    $classificationsMap[$titleLowerCase]['hostname']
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
                $records[] = new ActivityRecord($userId, $seq, $ts, $ts, $classId, $title, $newHostnames[$titleLowerCase] ?? null);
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
