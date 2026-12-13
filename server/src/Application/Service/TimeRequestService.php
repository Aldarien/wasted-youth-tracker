<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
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
        private readonly Clock $clock,
        private readonly MinutesGrantService $grants,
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
     * Gives the child `$minutes` more minutes of the limit the request was about, for today (and
     * unlocks it), then closes the alert. A refused grant leaves the alert open.
     *
     * @throws InvalidArgumentException when the alert is not an open request, the minutes are out of
     *         range or the limit has no daily minutes
     */
    public function approve(int $alertId, int $minutes): void
    {
        $alert = $this->openRequest($alertId);
        [, $userId, $limitId] = explode(':', $alert->conditionKey);
        try {
            $this->grants->grant($userId, (int) $limitId, $minutes);
        } catch (LimitNotOwnedByUserException) {
            throw new InvalidArgumentException('The time limit of this request no longer exists.');
        }
        $this->alerts->acknowledge($alertId, $this->clock->now()->getTimestamp());
    }

    private function openRequest(int $alertId): Alert
    {
        foreach ($this->alerts->unacknowledged(AlertCaps::OPEN) as $alert) {
            if ($alert->id === $alertId && $alert->type === AlertType::TimeRequest) {
                return $alert;
            }
        }
        throw new InvalidArgumentException('This request is no longer open.');
    }
}
