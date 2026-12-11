<?php

namespace Zieren\WYT\Application\Event;

use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Event\UserCreated;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

/** Gives a new child's Total limit the default daily minutes of the global settings. */
final class ApplyTotalLimitDefaultConfig
{
    public function __construct(
        private readonly ConfigRepositoryInterface $configRepository
    ) {
    }

    public function __invoke(UserCreated $event): void
    {
        $value = $this->configRepository->getGlobalConfigValue(
            Defaults::TOTAL_LIMIT_MINUTES_DAY_CONFIG_KEY
        );
        // The global settings take any text; one that is no number would break the time calculation.
        // A 0 is not stored: it gives the same time as no minutes, but would override time windows.
        if ($value !== null && ctype_digit($value) && (int) $value > 0) {
            $this->configRepository->setLimitConfig($event->totalLimitId, 'minutes_day', $value);
        }
    }
}
