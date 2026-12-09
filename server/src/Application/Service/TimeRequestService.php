<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Infrastructure\I18n\Preferences;

/**
 * A child asks for more time ("extension request", docs/api/v1.md `POST /v1/time-request`).
 *
 * The request is an alert of the type `time_request`, so it reaches the parent through the
 * channels alerts already use (the console, email, ntfy). Its condition key names the child, the
 * total limit and a ten-minute window: asking again inside that window raises nothing new, so a
 * child cannot flood the parent. The parent approves with a number of minutes (the day's override
 * of that limit is raised) or dismisses the alert, which is the refusal.
 */
class TimeRequestService
{
    public const PREFIX = 'time_request';
    public const WINDOW_SECONDS = 600;
    public const MAX_MINUTES = 240;

    public function __construct(
        private readonly DeviceAccountService $accounts,
        private readonly LimitRepositoryInterface $limits,
        private readonly AlertRepositoryInterface $alerts,
        private readonly RxService $rx,
        private readonly OverrideManagementService $overrides,
        private readonly Clock $clock,
        private readonly SlotParser $slotParser,
        private readonly Preferences $preferences = new Preferences()
    ) {
    }

    /**
     * @return string `sent`, `already_sent` (asked a moment ago) or `not_tracked` (nobody to ask for)
     */
    public function request(Device $device, string $sid, string $accountName): string
    {
        $account = $this->accounts->resolve($device, $sid, $accountName);
        if (!$account->isTracked() || $account->userId === null) {
            return 'not_tracked';
        }
        $limit = $this->limits->findTotalLimitForUser($account->userId);
        if ($limit === null) {
            return 'not_tracked';
        }
        $now = $this->clock->now()->getTimestamp();
        $key = implode(':', [self::PREFIX, $account->userId, $limit->id, intdiv($now, self::WINDOW_SECONDS)]);
        $who = $account->userId;
        $raised = $this->alerts->raise(new Alert(
            null,
            AlertType::TimeRequest,
            $key,
            $this->preferences->t('{name} asks for more time ({limit}).', ['name' => $who, 'limit' => $limit->name]),
            $now
        ));
        return $raised ? 'sent' : 'already_sent';
    }

    /**
     * Gives the child `$minutes` more minutes of the limit the request was about, for today, and
     * closes the alert.
     *
     * @throws InvalidArgumentException when the alert is not an open request or the minutes are out of range
     */
    public function approve(int $alertId, int $minutes): void
    {
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new InvalidArgumentException('Give between 1 and ' . self::MAX_MINUTES . ' minutes.');
        }
        $alert = $this->openRequest($alertId);
        [, $userId, $limitId] = explode(':', $alert->conditionKey);
        $usage = $this->rx->usageToday($userId)[(int) $limitId] ?? null;
        if ($usage === null) {
            throw new InvalidArgumentException('The time limit of this request no longer exists.');
        }
        // What the child has had today (the allowance, or more when it overran by the grace
        // period), plus the minutes granted: the child is left with exactly those minutes.
        $hadSeconds = max($usage['allowance'] ?? 0, $usage['spent']);
        $date = $this->clock->now()->format('Y-m-d');
        $this->overrides->setMinutes($userId, $date, (int) $limitId, intdiv($hadSeconds + 59, 60) + $minutes);
        // Outside the allowed hours the minutes alone change nothing: open a window for them, from now.
        if ($usage['slots'] !== null) {
            $this->overrides->setSlots(
                $userId,
                $date,
                (int) $limitId,
                $this->slotParser->withWindowFromNow($usage['slots'], $minutes)
            );
        }
        $this->alerts->acknowledge($alertId, $this->clock->now()->getTimestamp());
    }

    private function openRequest(int $alertId): Alert
    {
        foreach ($this->alerts->unacknowledged(200) as $alert) {
            if ($alert->id === $alertId && $alert->type === AlertType::TimeRequest) {
                return $alert;
            }
        }
        throw new InvalidArgumentException('This request is no longer open.');
    }
}
