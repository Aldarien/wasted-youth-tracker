<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Service\SlotParser;

/**
 * "N more minutes today" for one limit of a child: shared by approving a time request and by the
 * parent granting minutes outright.
 */
class MinutesGrantService
{
    public function __construct(
        private readonly RxService $rx,
        private readonly OverrideManagementService $overrides,
        private readonly Clock $clock,
        private readonly SlotParser $slotParser
    ) {
    }

    /**
     * Leaves the child with `$minutes` more minutes of the limit today.
     *
     * @throws InvalidArgumentException when the minutes are out of range or the limit no longer exists
     */
    public function grant(string $userId, int $limitId, int $minutes): void
    {
        if ($minutes < 1 || $minutes > TimeRequestService::MAX_MINUTES) {
            throw new InvalidArgumentException('Give between 1 and ' . TimeRequestService::MAX_MINUTES . ' minutes.');
        }
        $usage = $this->rx->usageToday($userId)[$limitId] ?? null;
        if ($usage === null) {
            throw new InvalidArgumentException('The time limit of this request no longer exists.');
        }
        // What the child has had today (the allowance, or more when it overran by the grace
        // period), plus the minutes granted: the child is left with exactly those minutes.
        $hadSeconds = max($usage['allowance'] ?? 0, $usage['spent']);
        $date = $this->clock->now()->format('Y-m-d');
        $this->overrides->setMinutes($userId, $date, $limitId, intdiv($hadSeconds + 59, 60) + $minutes);
        // Outside the allowed hours the minutes alone change nothing: open a window for them, from now.
        if ($usage['slots'] !== null) {
            $this->overrides->setSlots($userId, $date, $limitId, $this->slotParser->withWindowFromNow($usage['slots'], $minutes));
        }
    }
}
