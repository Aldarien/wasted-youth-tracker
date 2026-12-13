<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** ParentApi::openAlerts: the open alerts alone, for the banner that does not need the rules. */
final class ParentApiOpenAlertsTest extends ParentApiTestCase
{
    private function raise(int $count): void
    {
        $alerts = $this->service(AlertRepositoryInterface::class);
        for ($i = 1; $i <= $count; $i++) {
            $alerts->raise(new Alert(null, AlertType::TimeRequest, "k:$i", "alert number $i.", 1000 + $i));
        }
    }

    public function testItGivesTheFactsOfEachAlertAndNoRules(): void
    {
        $this->raise(1);

        $open = $this->service(ParentApi::class)->openAlerts();

        $this->assertCount(1, $open);
        $this->assertSame(['id', 'type', 'message', 'created_at'], array_keys($open[0]));
        $this->assertSame(['time_request', 'alert number 1.', 1001], [$open[0]['type'], $open[0]['message'], $open[0]['created_at']]);
        $this->assertSame($open, $this->get('/alerts')['alerts']);
    }

    public function testTheDefaultAndTheCeilingAreTheSameCap(): void
    {
        $this->raise(AlertCaps::OPEN + 5);
        $api = $this->service(ParentApi::class);

        $this->assertCount(AlertCaps::OPEN, $api->openAlerts());
        $this->assertCount(AlertCaps::OPEN, $api->openAlerts(AlertCaps::OPEN + 100));
        $this->assertCount(AlertCaps::BANNER, $api->openAlerts(AlertCaps::BANNER));
        $this->assertCount(1, $api->openAlerts(0), 'at least one');
        $this->assertSame($api->openAlerts(AlertCaps::BANNER), array_slice($api->openAlerts(), 0, AlertCaps::BANNER), 'the banner is the top of the list');
    }
}
