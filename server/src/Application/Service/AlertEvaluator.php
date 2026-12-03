<?php

namespace Zieren\WYT\Application\Service;

use Psr\Log\LoggerInterface;
use Zieren\WYT\Application\Command\EvaluateAlertsCommand;
use Zieren\WYT\Application\Report\WeeklyReportQuery;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertRules;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface;
use Zieren\WYT\Infrastructure\I18n\Preferences;

/**
 * Raises alerts (P4-2). Runs after every /v1/rx, so it stays cheap and never fails the request:
 *  - limit reached: free, derived from the result the request already computed (the child is
 *    using a limited app group and its budget is spent);
 *  - unclassified spike: one day scan, only when this request carried an unclassified window
 *    and the day's alert is not raised yet;
 *  - device offline: one query on the (tiny) devices table; the same check runs from
 *    bin/evaluate-alerts.php, because with every PC silent no request arrives.
 * Each condition has a deterministic key, so evaluating it again raises nothing new.
 */
class AlertEvaluator
{
    private ?AlertRules $rules = null;

    public function __construct(
        private readonly Clock $clock,
        private readonly AlertRepositoryInterface $alerts,
        private readonly ConfigRepositoryInterface $config,
        private readonly DeviceRepositoryInterface $devices,
        private readonly ReportQueryRepositoryInterface $activity,
        private readonly LoggerInterface $logger,
        /** The message is stored as written: in the language of the moment it is raised (APP_LANGUAGE). */
        private readonly Preferences $preferences = new Preferences()
    ) {
    }

    /** Command handler for the bus: alert evaluation must never break the client request. */
    public function __invoke(EvaluateAlertsCommand $command): void
    {
        try {
            $this->afterRx($command);
        } catch (\Throwable $e) {
            $this->logger->error('Alert evaluation failed', ['exception' => $e]);
        }
    }

    public function rules(): AlertRules
    {
        return $this->rules ??= AlertRules::fromConfig($this->config->getGlobalConfig());
    }

    /** @return int number of new alerts */
    public function afterRx(EvaluateAlertsCommand $command): int
    {
        return $this->limitReached($command) + $this->unclassified($command) + $this->devicesOffline();
    }

    /** @return int number of new alerts */
    public function devicesOffline(): int
    {
        $minutes = $this->rules()->offlineMinutes;
        if ($minutes <= 0) {
            return 0;
        }
        $now = $this->clock->now()->getTimestamp();
        $raised = 0;
        foreach ($this->devices->all() as $device) {
            if ($device->status() !== Device::STATUS_ACTIVE || $device->lastSeenAt === null) {
                continue;
            }
            if ($now - $device->lastSeenAt < $minutes * 60) {
                continue;
            }
            // The outage is identified by the last contact: a device that comes back and drops
            // again later has a new last contact, hence a new alert.
            $raised += $this->raise(
                AlertType::DeviceOffline,
                'offline:' . $device->id . ':' . $device->lastSeenAt,
                $this->preferences->t('{device} has not reported since {time}.', [
                    'device' => $device->name,
                    'time' => $this->clock->now()->setTimestamp($device->lastSeenAt)->format('Y-m-d H:i'),
                ])
            );
        }
        return $raised;
    }

    private function limitReached(EvaluateAlertsCommand $command): int
    {
        if (!$this->rules()->limitReached) {
            return 0;
        }
        $active = [];
        foreach ($command->result->classifications as $classification) {
            foreach ($classification->limitIds as $limitId) {
                $active[$limitId] = true;
            }
        }
        $date = $this->clock->now()->format('Y-m-d');
        $raised = 0;
        foreach ($command->result->timeLeftByLimit as $limitId => $timeLeft) {
            if (!isset($active[$limitId]) || $timeLeft->isLocked() || $timeLeft->totalSeconds() > 0) {
                continue;
            }
            $raised += $this->raise(
                AlertType::LimitReached,
                "limit:{$command->userId}:{$limitId}:{$date}",
                $this->preferences->t('{name} used up the time limit "{limit}" today.', [
                    'name' => $command->userId,
                    'limit' => $command->result->limitNames[$limitId] ?? $limitId,
                ])
            );
        }
        return $raised;
    }

    private function unclassified(EvaluateAlertsCommand $command): int
    {
        $minutes = $this->rules()->unclassifiedMinutes;
        if ($minutes <= 0) {
            return 0;
        }
        $seen = false;
        foreach ($command->result->classifications as $classification) {
            $seen = $seen || $classification->classId === Defaults::DEFAULT_CLASS_ID;
        }
        $now = $this->clock->now();
        $key = "unclassified:{$command->userId}:" . $now->format('Y-m-d');
        if (!$seen || $this->alerts->has($key)) {
            return 0;
        }
        $ranges = [];
        foreach ($this->activity->intervals($command->userId, $now->setTime(0, 0), $now) as $row) {
            if ($row['classId'] === Defaults::DEFAULT_CLASS_ID) {
                $ranges[] = [$row['from'], $row['to']];
            }
        }
        if (WeeklyReportQuery::unionSeconds($ranges) < $minutes * 60) {
            return 0;
        }
        return $this->raise(
            AlertType::UnclassifiedSpike,
            $key,
            $this->preferences->t(
                '{name} spent {minutes} minutes or more today on windows no activity matches. Check the dashboard for new apps.',
                ['name' => $command->userId, 'minutes' => $minutes]
            )
        );
    }


    private function raise(AlertType $type, string $key, string $message): int
    {
        if ($this->alerts->has($key)) {
            return 0;
        }
        return $this->alerts->raise(new Alert(null, $type, $key, $message, $this->clock->now()->getTimestamp())) ? 1 : 0;
    }
}
