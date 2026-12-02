<?php

namespace Zieren\WYT\Infrastructure\Http;

use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** Twig global `alertBanner`: {{ alertBanner.alerts }} is queried lazily, only on pages that show the banner. */
final class AlertBanner
{
    public function __construct(private readonly AlertRepositoryInterface $alerts)
    {
    }

    /** @return list<Alert> */
    public function alerts(): array
    {
        try {
            return $this->alerts->unacknowledged(20);
        } catch (\Throwable) {
            return []; // a banner must never take the page down (e.g. before the migration ran)
        }
    }
}
