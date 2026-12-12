<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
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
        private readonly SlotParser $slotParser,
        private readonly TransactionManagerInterface $transactions
    ) {
    }

    /**
     * Leaves the child with `$minutes` more minutes of the limit today.
     *
     * Also unlocks the limit for today. Nothing is written when it is refused, and the writes
     * (unlock, minutes, window) are all applied or none.
     *
     * @throws InvalidArgumentException when the minutes are out of range or the limit has no daily minutes
     * @throws LimitNotOwnedByUserException when the limit is not the child's
     */
    public function grant(string $userId, int $limitId, int $minutes): void
    {
        if ($minutes < 1 || $minutes > TimeRequestService::MAX_MINUTES) {
            throw new InvalidArgumentException('Give between 1 and ' . TimeRequestService::MAX_MINUTES . ' minutes.');
        }
        // usageToday lists only the child's own limits, so a missing one is not the child's (or gone):
        // that is answered before anything about the limit's minutes is.
        $usage = $this->rx->usageToday($userId)[$limitId] ?? null;
        if ($usage === null) {
            throw new LimitNotOwnedByUserException('Limit does not belong to user');
        }
        if ($usage['allowance'] === null) {
            throw new InvalidArgumentException(
                'That limit has no daily minutes, so more minutes would restrict it. Set its daily minutes first.'
            );
        }
        // What the child has had today (the allowance, or more when it overran by the grace
        // period), plus the minutes granted: the child is left with exactly those minutes.
        $hadSeconds = max($usage['allowance'], $usage['spent']);
        $date = $this->clock->now()->format('Y-m-d');
        $this->transactions->run(function () use ($userId, $limitId, $minutes, $date, $hadSeconds, $usage): void {
            $this->overrides->unlock($userId, $date, $limitId);
            $this->overrides->setMinutes($userId, $date, $limitId, intdiv($hadSeconds + 59, 60) + $minutes);
            // Outside the allowed hours the minutes alone change nothing: open a window for them, from now.
            if ($usage['slots'] !== null) {
                $this->overrides->setSlots($userId, $date, $limitId, $this->slotParser->withWindowFromNow($usage['slots'], $minutes));
            }
        });
    }
}
