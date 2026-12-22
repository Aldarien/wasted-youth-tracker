<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** The banner is read once per request, and every request reads it anew. */
final class AlertBannerRequestTest extends PageTestCase
{
    public function testEachRequestShowsTheAlertsOfItsOwnMoment(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $alerts = $this->service(AlertRepositoryInterface::class);
        $alerts->raise(new Alert(null, AlertType::LimitReached, 'k:1', 'first alert.', $now - 10));

        $before = $this->page('/');
        $alerts->acknowledgeAll($now);
        $after = $this->page('/');
        $alerts->raise(new Alert(null, AlertType::DeviceOffline, 'k:2', 'second alert.', $now - 5));
        $later = $this->page('/');

        $this->assertSame(1, substr_count($before, 'data-alert-id='), 'one toast');
        $this->assertSame(0, substr_count($after, 'data-alert-id='));
        $this->assertStringContainsString('second alert.', $later);
        $this->assertStringNotContainsString('first alert.', $later);
    }
}
