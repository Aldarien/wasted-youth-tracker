<?php

namespace Zieren\WYT\Application\Service;

use DateTimeImmutable;
use Zieren\WYT\Application\ValueObject\RxResult;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\OverrideRepositoryInterface;
use Zieren\WYT\Domain\Service\TimeCalculationService;

class RxService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly RecordActivityService $recordActivityService,
        private readonly TimeCalculationService $timeCalculationService,
        private readonly \Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface $activityRepository,
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly LimitRepositoryInterface $limitRepository,
        private readonly OverrideRepositoryInterface $overrideRepository
    ) {
    }

    /**
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     */
    public function handle(string $userId, string $lastError, array $titles, array $hostnames = []): string
    {
        return $this->buildResponse($this->process($userId, $lastError, $titles, $hostnames));
    }

    /**
     * Records the activity and returns the structured result (limits, time left, per-window limit ids).
     *
     * @param string[] $titles
     * @param string[]|null[] $hostnames
     * @param array<int, \Zieren\WYT\Domain\ValueObject\WindowSource> $sources by window, as $titles
     */
    public function process(string $userId, string $lastError, array $titles, array $hostnames = [], ?int $deviceId = null, array $sources = []): RxResult
    {
        $classifications = $this->recordActivityService->execute($userId, $lastError, $titles, $hostnames, $deviceId, $sources);

        return $this->snapshot($userId, $classifications);
    }

    /**
     * Limits and time left for a child without recording anything (replayed batches, batches that
     * only recorded earlier samples).
     *
     * @param \Zieren\WYT\Domain\ValueObject\ClassificationResult[] $classifications
     */
    public function snapshot(string $userId, array $classifications = []): RxResult
    {
        $limitNames = [];
        foreach ($this->limitRepository->findByUser($userId) as $limit) {
            $limitNames[$limit->id] = $limit->name;
        }

        return new RxResult($this->computeTimeLeftForUser($userId), $limitNames, $classifications);
    }

    /**
     * @return array<int, \Zieren\WYT\Domain\ValueObject\TimeLeft>
     */
    private function computeTimeLeftForUser(string $userId): array
    {
        $limits = $this->limitRepository->findByUser($userId);
        $overrides = $this->overridesToday($userId);
        $timeSpentByLimitAndDate = $this->timeSpentByLimitAndDate($userId);

        $timeLeftByLimit = [];
        foreach ($limits as $limit) {
            $config = $this->configRepository->getLimitConfig($limit->id);
            $config['name'] = $limit->name;
            $config['is_total'] = false;
            $timeLeftByLimit[$limit->id] = $this->timeCalculationService->computeTimeLeftToday(
                $config,
                $overrides[$limit->id] ?? [],
                $timeSpentByLimitAndDate[$limit->id] ?? []
            );
        }
        ksort($timeLeftByLimit, SORT_NUMERIC);
        return $timeLeftByLimit;
    }

    /**
     * Today's allowance of each limit of the child and what was already used of it, in seconds: what
     * a parent adds minutes to when a child asks for more time, and the time windows of today. The
     * allowance is null when no minutes are set, the windows when the whole day is open.
     *
     * @return array<int, array{allowance: ?int, spent: int, slots: ?string}> keyed by limit id
     */
    public function usageToday(string $userId): array
    {
        $overrides = $this->overridesToday($userId);
        $spentByLimitAndDate = $this->timeSpentByLimitAndDate($userId);
        $today = $this->clock->now()->format('Y-m-d');

        $usage = [];
        foreach ($this->limitRepository->findByUser($userId) as $limit) {
            $config = $this->configRepository->getLimitConfig($limit->id);
            $usage[$limit->id] = [
                'allowance' => $this->timeCalculationService->allowanceSecondsToday(
                    $config,
                    $overrides[$limit->id] ?? []
                ),
                'spent' => $spentByLimitAndDate[$limit->id][$today] ?? 0,
                'slots' => $this->timeCalculationService->slotsSpecToday($config, $overrides[$limit->id] ?? []),
            ];
        }
        return $usage;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function overridesToday(string $userId): array
    {
        return $this->overrideRepository->findByUserForDate($userId, $this->clock->now()->format('Y-m-d'));
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function timeSpentByLimitAndDate(string $userId): array
    {
        $rawRows = $this->activityRepository->queryTimeSpentByLimitAndDate(
            $userId,
            $this->getWeekStart($this->clock->now()),
            null
        );
        return $this->timeCalculationService->computeTimeSpentByLimitAndDate($rawRows);
    }

    private function getWeekStart(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $dayOfWeek = ((int) $date->format('w') + 6) % 7;
        return $date->setTime(0, 0)->modify("-{$dayOfWeek} days");
    }

    private function buildResponse(RxResult $result): string
    {
        $response = [];
        foreach ($result->timeLeftByLimit as $limitId => $timeLeft) {
            $response[] = $limitId . ';' . $timeLeft->toClientResponse() . ';' . ($result->limitNames[$limitId] ?? '');
        }
        $response[] = '';

        foreach ($result->classifications as $classification) {
            $response[] = implode(',', $classification->limitIds);
        }

        return implode("\n", $response);
    }
}
