<?php

namespace Zieren\WYT\Application\ViewModel;

final class BudgetStatusView
{
    /**
     * @param ?string $opensAt "HH:MM" when the next allowed time window of today starts, when the
     *                         limit is outside its windows right now; null otherwise
     */
    public function __construct(
        public readonly string $name,
        public readonly int $remainingSeconds,
        public readonly bool $locked,
        public readonly bool $noLimit,
        public readonly ?string $opensAt = null,
        public readonly ?int $limitId = null
    ) {
    }
}
