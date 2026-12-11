<?php

namespace Zieren\WYT\Application\Query;

use Zieren\WYT\Application\ViewModel\BudgetStatusView;
use Zieren\WYT\Application\ViewModel\ChildStatusView;
use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Application\ViewModel\SetupProgressView;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\Limit;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\OverrideRepositoryInterface;
use Zieren\WYT\Domain\Service\TimeCalculationService;

class DashboardQueryService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ActivityQueryRepositoryInterface $activityRepository,
        private readonly ClassRepositoryInterface $classRepository,
        private readonly LimitRepositoryInterface $limitRepository,
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly OverrideRepositoryInterface $overrideRepository,
        private readonly ClassLimitMappingRepositoryInterface $mappingRepository,
        private readonly TimeCalculationService $timeCalculationService
    ) {
    }

    /**
     * @param User[] $users
     */
    public function getView(array $users): DashboardView
    {
        $to = $this->clock->now();
        $from = $to->modify('-1 day');
        $todayStart = $to->setTime(0, 0);

        $recentActivity = [];
        $unclassified = [];
        $perSite = [];
        $totalLimitCount = 0;
        $hasBudget = false;
        $hasAppGroup = false;
        $hasMapping = false;
        $children = [];

        $classes = $this->classRepository->findAll();
        foreach ($classes as $class) {
            if ($class->id !== Defaults::DEFAULT_CLASS_ID) {
                $hasAppGroup = true;
                if ($this->mappingRepository->findLimitIdsByClass($class->id)) {
                    $hasMapping = true;
                }
            }
        }

        foreach ($users as $user) {
            $limits = $this->limitRepository->findByUser($user->id);
            $budgets = [];
            $hasUserTotalLimit = false;

            foreach ($limits as $limit) {
                if ($limit->id === $user->totalLimitId) {
                    $hasUserTotalLimit = true;
                } else {
                    $hasBudget = true;
                }
                $budgets[] = $this->buildBudget($user->id, $limit, $todayStart);
            }

            if ($hasUserTotalLimit) {
                $totalLimitCount++;
            }

            $rows = $this->activityRepository->queryTitleSequence($user->id, $from, $to);
            $lastSeen = $rows ? date('Y-m-d H:i:s', $rows[0][1]) : null;
            $isLive = $this->isLiveNow($user->id, $lastSeen);
            $nowTitle = ($isLive && $rows) ? $rows[0][3] : null;
            $nowClass = ($isLive && $rows) ? $rows[0][2] : null;
            $nowSite = ($isLive && $rows) ? $rows[0][4] : null;
            $children[$user->id] = new ChildStatusView(
                $lastSeen,
                $isLive,
                $nowTitle,
                $nowClass,
                $nowSite,
                $this->getUnackedError($user),
                $budgets,
                $rows ? (int) $rows[0][1] : null
            );

            $todayStartTs = $todayStart->getTimestamp();
            $nowTs = $to->getTimestamp();
            $perSiteByHostname = [];
            foreach (array_slice($rows, 0, 50) as $row) {
                // setTimestamp keeps the app's zone; createFromFormat('U') would give UTC.
                $rowStart = $to->setTimestamp((int) $row[0]);
                $durationSeconds = $row[1] - $row[0];
                $durationMinutes = (int) round($durationSeconds / 60);
                $duration = $durationMinutes < 1 ? 'less than 1 min' : $durationMinutes . ' min';
                $recentActivity[] = [
                    'user' => $user->id,
                    'from' => $row[0],
                    'to' => $row[1],
                    'time' => $rowStart->format('H:i'),
                    'duration' => $duration,
                    'class' => $row[2],
                    'title' => $row[3],
                    'site' => $row[4],
                    'device' => $row[5] ?? null,
                    'process' => $row[6] ?? null,
                    'path' => $row[7] ?? null,
                    'url' => $row[8] ?? null,
                ];
            }

            foreach ($rows as $row) {
                $hostname = $row[4];
                if ($hostname === null || $hostname === '') {
                    continue;
                }
                $start = max($row[0], $todayStartTs);
                $end = min($row[1], $nowTs);
                if ($end <= $start) {
                    continue;
                }
                if (!isset($perSiteByHostname[$hostname])) {
                    $perSiteByHostname[$hostname] = ['seconds' => 0, 'lastSeen' => 0, 'devices' => [], 'programs' => []];
                }
                self::addSource($perSiteByHostname[$hostname], $row);
                $perSiteByHostname[$hostname]['seconds'] += $end - $start;
                $perSiteByHostname[$hostname]['lastSeen'] = max($perSiteByHostname[$hostname]['lastSeen'], $row[1]);
            }
            foreach ($perSiteByHostname as $hostname => $data) {
                $perSite[] = [
                    'user' => $user->id,
                    'site' => $hostname,
                    'seconds' => $data['seconds'],
                    'lastSeen' => $data['lastSeen'],
                    'devices' => $data['devices'],
                    'programs' => $data['programs'],
                ];
            }

            // Windows of one app (a browser with many tabs) are one line: grouped by the same
            // app name the rule suggestions use, the biggest first.
            $apps = [];
            $rowsByTitle = [];
            foreach ($rows as $row) {
                $rowsByTitle[$row[3]][] = $row;
            }
            foreach ($this->activityRepository->queryTopUnclassified($user->id, $from, $to, false, 50) as $row) {
                $app = RuleSuggestionService::keyFor((string) $row[1]) ?? (string) $row[1];
                $id = mb_strtolower($app);
                $apps[$id] ??= ['user' => $user->id, 'app' => $app, 'seconds' => 0, 'title' => (string) $row[1], 'titles' => [], 'lastSeen' => $row[2], 'devices' => [], 'programs' => []];
                $apps[$id]['seconds'] += $row[0];
                $apps[$id]['titles'][] = (string) $row[1];
                foreach ($rowsByTitle[$row[1]] ?? [] as $seen) {
                    self::addSource($apps[$id], $seen);
                }
                $apps[$id]['lastSeen'] = max($apps[$id]['lastSeen'], $row[2]);
            }
            uasort($apps, static fn (array $a, array $b): int => $b['seconds'] <=> $a['seconds']);
            foreach (array_slice($apps, 0, 5) as $app) {
                // The repository writes this time in the app's zone, which is the clock's.
                $app['lastSeenAt'] = (new \DateTimeImmutable($app['lastSeen'], $to->getTimezone()))->getTimestamp();
                $unclassified[] = $app;
            }
        }

        return new DashboardView(
            new SetupProgressView(
                count($users) > 0,
                $hasBudget,
                $hasAppGroup,
                $hasMapping
            ),
            count($users),
            count($classes),
            $totalLimitCount,
            $recentActivity,
            $unclassified,
            $children,
            $perSite
        );
    }

    /**
     * Adds the PC and the program of a title sequence row to a summary line. The rows come newest
     * first, so each program keeps the path and page address it was last seen with.
     *
     * @param array<string, mixed> $line with the lists `devices` and `programs`
     * @param array<int, mixed> $row
     */
    private static function addSource(array &$line, array $row): void
    {
        $device = $row[5] ?? null;
        if ($device !== null && !in_array($device, $line['devices'], true)) {
            $line['devices'][] = $device;
        }
        $process = $row[6] ?? null;
        if ($process !== null) {
            $line['programs'][$process] ??= ['process' => $process, 'path' => $row[7] ?? null, 'url' => $row[8] ?? null];
        }
    }

    private function getUnackedError(User $user): string
    {
        if (!$user->lastError) {
            return '';
        }
        if (substr($user->lastError, 0, 15) === $user->ackedError) {
            return '';
        }
        return $user->lastError;
    }

    private function isLiveNow(string $userId, ?string $lastSeen): bool
    {
        if ($lastSeen === null) {
            return false;
        }
        $sampleInterval = $this->configRepository->getClientInt($userId, 'sample_interval_seconds') ?? 15;
        $threshold = $sampleInterval + 30;
        $cutoff = $this->clock->now()->modify("-{$threshold} seconds")->format('Y-m-d H:i:s');
        return $lastSeen >= $cutoff;
    }

    private function buildBudget(string $userId, Limit $limit, \DateTimeImmutable $todayStart): BudgetStatusView
    {
        $overrides = $this->overrideRepository->findByUserForDate(
            $userId,
            $this->clock->now()->format('Y-m-d')
        );
        $rawRows = $this->activityRepository->queryTimeSpentByLimitAndDate(
            $userId,
            $todayStart,
            null
        );
        $timeSpentByLimitAndDate = $this->timeCalculationService->computeTimeSpentByLimitAndDate($rawRows);
        $config = $this->configRepository->getLimitConfig($limit->id);
        $config['name'] = $limit->name;
        $config['is_total'] = false;
        $timeLeft = $this->timeCalculationService->computeTimeLeftToday(
            $config,
            $overrides[$limit->id] ?? [],
            $timeSpentByLimitAndDate[$limit->id] ?? []
        );

        $noLimit = !$timeLeft->isLocked() && $timeLeft->totalSeconds() === PHP_INT_MAX;

        // Outside the allowed windows there is no time left until the next one opens.
        $opensAt = !$timeLeft->isLocked() && $timeLeft->currentSlotRange() === null
            ? ($timeLeft->nextSlotRange()['from'] ?? null)
            : null;

        return new BudgetStatusView(
            $limit->name,
            $noLimit ? 0 : $timeLeft->currentSeconds(),
            $timeLeft->isLocked(),
            $noLimit,
            $opensAt,
            $limit->id
        );
    }
}
