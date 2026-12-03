<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/** The "History" tab of a child's page: the last 90 days, newest first, with the PC. */
final class ChildHistoryUiTest extends WebTestCase
{
    private App $app;
    private PdoActivityRepository $activity;
    private int $deviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        $container->get(UserManagementServiceInterface::class)->addUser('kevin');
        $device = $container->get(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1));
        $this->deviceId = (int) $device->id;
        $this->activity = new PdoActivityRepository($this->connection);
    }

    private function save(string $title, int $daysAgo, ?int $deviceId): void
    {
        $ts = time() - $daysAgo * 86400 - 60;
        $this->activity->save(new ActivityRecord('kevin', $daysAgo, $ts, $ts + 30, 1, $title, 'example.com', $deviceId));
    }

    private function page(string $query = ''): string
    {
        return (string) $this->request($this->app, 'GET', '/children/kevin' . $query)->getBody();
    }

    public function testTheHistoryShowsNinetyDaysWithThePc(): void
    {
        $this->save('Recent window', 1, $this->deviceId);
        $this->save('Old window', 80, null);
        $this->save('Ancient window', 100, $this->deviceId);

        $html = $this->page();

        $this->assertStringContainsString('data-tab="history"', $html);
        $this->assertStringContainsString('Recent window', $html);
        $this->assertStringContainsString('Study PC', $html);
        $this->assertStringContainsString('Old window', $html);
        $this->assertStringNotContainsString('Ancient window', $html);
        $this->assertStringContainsString('Nothing older.', $this->page('?history=2'));
    }
}
