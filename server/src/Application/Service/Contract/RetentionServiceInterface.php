<?php

namespace Zieren\WYT\Application\Service\Contract;

use DateTimeImmutable;
use Zieren\WYT\Application\Service\RetentionStatus;

interface RetentionServiceInterface
{
    public function getStatus(): RetentionStatus;

    /**
     * @param int|null $days null clears the policy
     * @throws \InvalidArgumentException when out of range
     */
    public function setRetentionDays(?int $days): void;

    public function recordPrune(DateTimeImmutable $cutoff): void;
}
