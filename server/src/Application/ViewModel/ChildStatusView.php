<?php

namespace Zieren\WYT\Application\ViewModel;

final class ChildStatusView
{
    /**
     * @param BudgetStatusView[] $budgets
     */
    public function __construct(
        public readonly ?string $lastSeen,
        public readonly bool $isLive,
        public readonly ?string $nowTitle,
        public readonly ?string $nowClass,
        public readonly ?string $nowSite,
        public readonly string $unackedError,
        public readonly array $budgets,
        public readonly ?int $lastSeenAt = null
    ) {
    }
}
