<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Zieren\WYT\Application\Action\V1\GetConfigV1Action;
use Zieren\WYT\Application\Action\V1\PostRxV1Action;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * P1-6.3 / P1-6.4: the child of a /v1 request is resolved from (authenticated device, reported SID).
 */
final class AccountMappingV1Test extends WebTestCase
{
    private const SID = 'S-1-5-21-1-2-3-1001';

    private FrozenClock $clock;
    private PostRxV1Action $rx;
    private GetConfigV1Action $config;
    private DeviceAccountRepositoryInterface $accounts;
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $this->clock = new FrozenClock(new DateTimeImmutable('@1767225600'));
        $container->set(Clock::class, $this->clock);
        $container->get(UserManagementServiceInterface::class)->addUser('kevin');
        $container->get(UserManagementServiceInterface::class)->addUser('lena');
        $this->rx = $container->get(PostRxV1Action::class);
        $this->config = $container->get(GetConfigV1Action::class);
        $this->accounts = $container->get(DeviceAccountRepositoryInterface::class);
        $this->device = $container->get(DeviceRepositoryInterface::class)->add(new Device(null, 'pc', null, null, 1));
    }

    /** @return array<string, mixed> */
    private function rx(string $sid = self::SID, string $name = 'kevin', string $title = 'Minecraft'): array
    {
        $body = json_encode([
            'account' => ['sid' => $sid, 'name' => $name],
            'last_error' => '',
            'windows' => [['title' => $title, 'hostname' => null, 'process' => 'javaw.exe']],
        ], JSON_THROW_ON_ERROR);
        $response = ($this->rx)(
            (new ServerRequest('POST', '/v1/rx'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create($body)),
            new Response()
        );
        $this->assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function config(string $sid = self::SID): array
    {
        $response = ($this->config)(
            (new ServerRequest('GET', '/v1/config'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withQueryParams(['sid' => $sid]),
            new Response()
        );
        $this->assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function recordedRows(): int
    {
        return count($this->connection->query('SELECT 1 FROM activity'));
    }

    private function account(string $sid = self::SID): DeviceAccount
    {
        $account = $this->accounts->findByDeviceAndSid((int) $this->device->id, $sid);
        $this->assertNotNull($account);
        return $account;
    }

    public function testTrackedAccountIsRecordedForItsChildWithLimits(): void
    {
        $first = $this->rx();
        $this->accounts->assign((int) $this->account()->id, 'kevin');

        $r = $this->rx();

        $this->assertSame(['status' => 'unassigned'], $first['account']);
        $this->assertSame(['status' => 'mapped'], $r['account']);
        $this->assertNotSame([], $r['limits']);
        $this->assertSame('kevin', $this->connection->queryFirstRow('SELECT user FROM activity')['user'] ?? null);
    }

    public function testRecordedActivityNamesThePcInTheHistory(): void
    {
        $this->rx();
        $this->accounts->assign((int) $this->account()->id, 'kevin');
        $this->rx();

        $history = new PdoActivityRepository($this->connection);
        $now = $this->clock->now()->getTimestamp();
        $newest = $history->queryNewestPage('kevin', $now - 100, $now + 100, 10, 0);
        $sequence = $history->queryTitleSequence('kevin', $this->clock->now()->modify('-1 day'), $this->clock->now()->modify('+1 day'));

        $this->assertSame('pc', $sequence[0][5]);
        $this->assertSame('pc', $newest[0]['device']);
        $this->assertSame(
            (int) $this->device->id,
            (int) ($this->connection->queryFirstRow('SELECT device_id FROM activity')['device_id'] ?? 0)
        );
    }

    public function testTwoAccountsOnOneDeviceAreRecordedForTheirOwnChild(): void
    {
        $this->rx(self::SID, 'kevin');
        $this->rx('S-1-5-21-1-2-3-1002', 'lena');
        $this->accounts->assign((int) $this->account()->id, 'kevin');
        $this->accounts->assign((int) $this->account('S-1-5-21-1-2-3-1002')->id, 'lena');

        $this->rx(self::SID, 'kevin', 'Minecraft');
        $this->rx('S-1-5-21-1-2-3-1002', 'lena', 'Roblox');

        $rows = $this->connection->query('SELECT user, title FROM activity ORDER BY user');
        $this->assertSame([['user' => 'kevin', 'title' => 'Minecraft'], ['user' => 'lena', 'title' => 'Roblox']], $rows);
    }

    public function testUntrackedAccountIsAcceptedButNothingIsRecordedAndNoLimitsApply(): void
    {
        $this->rx();
        $this->accounts->markUntracked((int) $this->account()->id);

        $r = $this->rx();

        $this->assertSame(['status' => 'untracked'], $r['account']);
        $this->assertSame([], $r['limits']);
        $this->assertSame([['limit_ids' => []]], $r['windows']);
        $this->assertSame(0, $this->recordedRows());
        $this->assertSame(['status' => 'untracked'], $this->config()['account'], 'no default limit when untracked');
    }

    public function testUnassignedAccountGetsNoLimitsAndNothingIsRecorded(): void
    {
        $r = $this->rx();

        $this->assertSame(['status' => 'unassigned'], $r['account']);
        $this->assertSame([], $r['limits']);
        $this->assertSame([['limit_ids' => []]], $r['windows']);
        $this->assertSame(0, $this->recordedRows());
    }

    public function testConfigUsesTheMappedChildsOverridesOnlyWhenTracked(): void
    {
        $config = $this->connection;
        $config->insert('global_config', ['k' => 'grace_period_seconds', 'v' => '45']);
        $config->insert('user_config', ['user' => 'kevin', 'k' => 'grace_period_seconds', 'v' => '99']);

        $before = $this->config();
        $this->accounts->assign((int) $this->account()->id, 'kevin');
        $after = $this->config();

        $this->assertSame('unassigned', $before['account']['status']);
        $this->assertSame(45, $before['settings']['grace_period_seconds']);
        $this->assertSame(['status' => 'mapped'], $after['account']);
        $this->assertSame(99, $after['settings']['grace_period_seconds']);
    }

    public function testRemovingTheChildMakesTheAccountUnassignedAgain(): void
    {
        $this->rx();
        $this->accounts->assign((int) $this->account()->id, 'lena');
        $this->connection->delete('users', 'id = %s', 'lena');

        $this->assertSame(['status' => 'unassigned'], $this->rx()['account']);
    }

    public function testFirstSightCreatesAnUnassignedRowAndLaterOnesKeepItFresh(): void
    {
        $this->assertNull($this->accounts->findByDeviceAndSid((int) $this->device->id, self::SID));

        $this->rx(self::SID, 'old-name');
        $created = $this->account();
        $this->clock->set(new DateTimeImmutable('@1767226600'));
        $this->rx(self::SID, 'new-name');
        $this->clock->set(new DateTimeImmutable('@1767227600'));
        $this->config(); // config only knows the SID: it refreshes last_seen but not the name

        $account = $this->account();
        $this->assertSame(DeviceAccount::MODE_UNASSIGNED, $created->mode);
        $this->assertSame(1767225600, $account->firstSeenAt);
        $this->assertSame(1767227600, $account->lastSeenAt);
        $this->assertSame('new-name', $account->windowsName);
        $this->assertCount(1, $this->accounts->findByDevice((int) $this->device->id));
    }

    public function testTheConfigurationNamesTheMappedChildsTotalLimit(): void
    {
        $this->config();
        $this->accounts->assign((int) $this->account()->id, 'kevin');
        $user = $this->connection->queryFirstRow('SELECT total_limit_id FROM users WHERE id = %s', 'kevin');

        $this->assertNotNull($user['total_limit_id'] ?? null);
        $this->assertSame((int) $user['total_limit_id'], $this->config()['enforcement']['total_limit_id']);
    }

    public function testRxRepeatsTheSettingsVersionOfTheConfiguration(): void
    {
        $before = $this->config()['settings_version'];
        $this->assertSame($before, $this->rx()['settings_version']);

        $this->connection->insert('global_config', ['k' => 'warn_seconds', 'v' => '120']);

        $after = $this->rx()['settings_version'];
        $this->assertNotSame($before, $after);
        $this->assertSame($after, $this->config()['settings_version']);
    }

    public function testConfigAloneAlsoRegistersAnUnknownAccount(): void
    {
        $this->config('S-1-5-21-9-9-9-1500');

        $this->assertTrue($this->account('S-1-5-21-9-9-9-1500')->isUnassigned());
    }

    public function testDeviceAddedWithAChildMapsOnlyTheFirstReportedAccountToIt(): void
    {
        $withChild = $this->getContainerDevices()->add(new Device(null, 'laptop', null, 'kevin', 1));
        $this->device = $withChild;

        $first = $this->rx(self::SID, 'kevin');
        $second = $this->rx('S-1-5-21-1-2-3-1002', 'guest');

        $this->assertSame(['status' => 'mapped'], $first['account']);
        $this->assertSame(['status' => 'unassigned'], $second['account']);
        $this->assertSame('kevin', $this->account()->userId);
        $this->assertNull($this->getContainerDevices()->findById((int) $withChild->id)?->defaultUserId);
    }

    private function getContainerDevices(): DeviceRepositoryInterface
    {
        return new \Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository($this->connection);
    }
}
