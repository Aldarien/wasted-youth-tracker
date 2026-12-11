<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

final class ParentApiOverviewTest extends ParentApiTestCase
{
    private App $app;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp();
        $this->secret = $this->token($this->app);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        return $container->get($id);
    }

    private function addChild(string $id): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser($id);
    }

    private function addLimit(string $child, string $name, string $key, string $value): int
    {
        $limits = $this->service(LimitManagementServiceInterface::class);
        $id = $limits->addLimit($child, $name);
        $limits->setLimitConfig($child, $id, $key, $value);
        return $id;
    }

    /** An activity of the default class, that is, one that no activity pattern covers. */
    private function saveActivity(string $child, string $title, int $from, int $to, ?string $site = null): void
    {
        (new PdoActivityRepository($this->connection))
            ->save(new ActivityRecord($child, $from, $from, $to, 1, $title, $site));
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        return $this->json($this->apiGet($this->app, '/overview', $this->secret));
    }

    public function testFreshInstallHasNoChildrenAndNoAttention(): void
    {
        $now = $this->service(Clock::class)->now();

        $overview = $this->overview();

        $this->assertSame(['date', 'time_zone', 'children', 'attention'], array_keys($overview));
        $this->assertSame($now->format('Y-m-d'), $overview['date']);
        $this->assertSame($now->getTimezone()->getName(), $overview['time_zone']);
        $this->assertSame([], $overview['children']);
        $this->assertSame([], $overview['attention']);
    }

    public function testChildStatusAndLimits(): void
    {
        $this->addChild('ana');
        $games = $this->addLimit('ana', 'Games', 'minutes_day', '10');

        $children = $this->overview()['children'];

        $this->assertCount(1, $children);
        $child = $children[0];
        $limits = array_column($child['limits'], null, 'name');
        unset($child['limits']);
        $this->assertSame(
            ['id' => 'ana', 'last_seen_at' => null, 'live' => false, 'now' => null, 'client_error' => ''],
            $child
        );
        $this->assertSame(
            [
                'limit_id' => $games,
                'name' => 'Games',
                'remaining_seconds' => 600,
                'locked' => false,
                'unlimited' => false,
                'opens_at' => null,
            ],
            $limits['Games']
        );
    }

    public function testAttentionListsErrorLockedLimitUnclassifiedAndUnassignedAccount(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $games = $this->addLimit('ana', 'Games', 'locked', '1');
        $users = $this->service(UserRepositoryInterface::class);
        $users->updateLastError('ana', 'Ana broke');
        $users->updateLastError('ben', 'Ben broke');
        $now = time();
        $this->saveActivity('ana', 'Level 1 - Blockcraft', $now - 780, $now - 60);
        $device = $this->service(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1));
        $account = $this->service(DeviceAccountRepositoryInterface::class)
            ->recordSighting((int) $device->id, 'S-1-5-21-1', 'guest', $now);

        $attention = $this->overview()['attention'];

        $this->assertSame(
            [
                ['type' => 'client_error', 'child' => 'ana', 'message' => 'Ana broke'],
                ['type' => 'limit_locked', 'child' => 'ana', 'limit_id' => $games, 'limit' => 'Games'],
                ['type' => 'client_error', 'child' => 'ben', 'message' => 'Ben broke'],
                ['type' => 'unclassified', 'child' => 'ana', 'app' => 'Blockcraft', 'seconds' => 720],
                ['type' => 'unassigned_account', 'account_id' => $account->id, 'name' => 'guest', 'device' => 'Study PC'],
            ],
            $attention
        );
    }

    public function testAttentionKeepsTheFirstFiveUnclassifiedAppsOverall(): void
    {
        $now = time();
        foreach (['ana', 'ben'] as $child) {
            $this->addChild($child);
            foreach (['Alpha', 'Bravo', 'Charlie'] as $i => $app) {
                $this->saveActivity($child, "Window - $app", $now - 1000 + $i * 200, $now - 900 + $i * 190);
            }
        }

        $attention = $this->overview()['attention'];

        $this->assertSame(['ana', 'ana', 'ana', 'ben', 'ben'], array_column($attention, 'child'));
    }

    public function testInvalidUtf8TitleDoesNotBreakTheAnswer(): void
    {
        $this->addChild('ana');
        $now = time();
        $this->saveActivity('ana', "caf\xC3", $now - 60, $now - 5);

        $child = $this->overview()['children'][0];

        $this->assertTrue($child['live']);
        $this->assertSame($now - 5, $child['last_seen_at']);
        $this->assertSame(['title' => "caf\u{FFFD}", 'class' => 'Default', 'site' => null], $child['now']);
    }

    public function testReadTokenIsEnoughAndNoTokenIsRefused(): void
    {
        $this->assertSame(200, $this->apiGet($this->app, '/overview', $this->secret)->getStatusCode());

        $response = $this->request($this->app, 'GET', '/api/parent/v1/overview');

        $this->assertSame(401, $response->getStatusCode());
    }
}
