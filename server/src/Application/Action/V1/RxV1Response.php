<?php

namespace Zieren\WYT\Application\Action\V1;

use Zieren\WYT\Application\ValueObject\RxResult;

/**
 * Renders an RxResult as the 200 body of POST /v1/rx (docs/api/v1.md section 4.3).
 */
final class RxV1Response
{
    /**
     * A device without a child gets no limits and nothing is recorded (interim rule, see
     * PostRxV1Action).
     *
     * @return array<string, mixed>
     */
    public static function unassigned(int $serverTime, int $windowCount): array
    {
        return [
            'server_time' => $serverTime,
            'account' => ['status' => 'unassigned'],
            'limits' => [],
            'windows' => array_fill(0, $windowCount, ['limit_ids' => []]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(RxResult $result, int $serverTime, int $windowCount): array
    {
        $limits = [];
        foreach ($result->timeLeftByLimit as $limitId => $timeLeft) {
            $limits[] = [
                'id' => $limitId,
                'name' => $result->limitNames[$limitId] ?? '',
                'locked' => $timeLeft->isLocked(),
                'remaining_seconds' => $timeLeft->currentSeconds(),
                'total_seconds' => $timeLeft->totalSeconds(),
                'current_slot' => $timeLeft->currentSlotRange(),
                'next_slot' => $timeLeft->nextSlotRange(),
            ];
        }

        $windows = [];
        for ($i = 0; $i < $windowCount; $i++) {
            $windows[] = ['limit_ids' => array_map('intval', $result->classifications[$i]->limitIds ?? [])];
        }

        return [
            'server_time' => $serverTime,
            'account' => ['status' => 'mapped'],
            'limits' => $limits,
            'windows' => $windows,
        ];
    }
}
