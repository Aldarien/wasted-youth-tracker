<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\Response;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;
use Nyholm\Psr7\ServerRequest;
use Zieren\WYT\Application\Action\V1\GetConfigV1Action;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceAccountRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;

final class ConfigV1Test extends IntegrationTestCase
{
    private PdoConfigRepository $config;
    private GetConfigV1Action $action;
    private PdoDeviceRepository $devices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = new PdoConfigRepository($this->connection);
        $clock = new FrozenClock(new \DateTimeImmutable('@1767225600'));
        $this->devices = new PdoDeviceRepository($this->connection);
        $this->action = new GetConfigV1Action(
            new \Zieren\WYT\Application\Service\DeviceConfigService(
                new ClientConfigService($this->config),
                new \Zieren\WYT\Infrastructure\Persistence\PdoLimitRepository($this->connection)
            ),
            $clock,
            new DeviceAccountService(new PdoDeviceAccountRepository($this->connection), $this->devices, $clock),
            // No installer on offer: no update is mentioned.
            new \Zieren\WYT\Application\Service\ClientUpdateService(new \Zieren\WYT\Application\Service\ClientPackageService(''))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $query = 'sid=S-1-5-21-1-2-3-1001', ?string $userId = null): array
    {
        parse_str($query, $params);
        // A device added with a child maps the first SID it reports to that child (interim rule).
        $device = $this->devices->add(new Device(null, 'pc', null, $userId, 1));
        $response = ($this->action)((new ServerRequest('GET', '/v1/config'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $device)
                ->withQueryParams($params), new Response());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        return ['status' => $response->getStatusCode()]
            + json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testDefaultsWhenNothingIsConfigured(): void
    {
        $r = $this->get();

        $this->assertSame(200, $r['status']);
        $this->assertSame(1767225600, $r['server_time']);
        $this->assertSame(['status' => 'unassigned', 'default_limit' => ['daily_seconds' => 1800]], $r['account']);
        $this->assertSame([
            'sample_interval_seconds' => 15,
            'grace_period_seconds' => 30,
            'kill_after_seconds' => 10,
            'offline_grace_period_seconds' => 60,
            'warn_seconds' => 300,
        ], $r['settings']);
        $this->assertSame(
            ['explorer.exe', 'AutoHotkey.exe', 'Wasted Youth Tracker.exe', 'LogiOverlay.exe'],
            $r['ignore_processes']
        );
        $this->assertSame([], $r['watch_processes']);
        $this->assertSame([
            'block_sites' => [], 'allow_sites' => [], 'block_apps' => [], 'allow_apps' => [], 'except_sites' => [], 'except_apps' => [],
            'only_allowed_sites' => false, 'only_allowed_apps' => false, 'expires_at' => null,
        ], $r['access']);
        $this->assertSame(['time_up' => 'none', 'on_return' => 'none', 'total_limit_id' => null], $r['enforcement']);
    }

    public function testBlockAndAllowListsMergeEveryoneAndTheChild(): void
    {
        $this->connection->insert('users', ['id' => 'kevin']);
        foreach ([['block', 'site', 'tiktok.com'], ['allow', 'site', 'wikipedia.org'], ['block', 'app', 'game.exe']] as [$mode, $kind, $what]) {
            $rule = new \Zieren\WYT\Application\ValueObject\AccessRule($kind, $mode, $what);
            $this->config->setGlobalConfig($rule->configKey(), $rule->pattern);
        }
        $own = new \Zieren\WYT\Application\ValueObject\AccessRule('site', 'block', 'youtube.com/shorts');
        $this->config->setUserConfig('kevin', $own->configKey(), $own->pattern);
        $this->config->setUserConfig('kevin', 'only_allowed_sites', 'true');
        $this->config->setUserConfig('kevin', 'time_up_action', 'logoff');
        $this->config->setUserConfig('kevin', 'return_action', 'shutdown');

        $kevin = $this->get('sid=S-1-5-21-1-2-3-1001', 'kevin');
        $this->assertSame(['tiktok.com', 'youtube.com/shorts'], $kevin['access']['block_sites']);
        $this->assertSame(['wikipedia.org'], $kevin['access']['allow_sites']);
        $this->assertSame(['game.exe'], $kevin['access']['block_apps']);
        $this->assertTrue($kevin['access']['only_allowed_sites']);
        $this->assertFalse($kevin['access']['only_allowed_apps']);
        $this->assertSame(['time_up' => 'logoff', 'on_return' => 'shutdown', 'total_limit_id' => null], $kevin['enforcement']);

        $other = $this->get('sid=S-1-5-21-1-2-3-1002');
        $this->assertSame(['tiktok.com'], $other['access']['block_sites'], 'an unassigned account gets only the global list');
        $this->assertFalse($other['access']['only_allowed_sites']);
        $this->assertSame(['time_up' => 'none', 'on_return' => 'none', 'total_limit_id' => null], $other['enforcement']);
    }

    public function testTheSettingsVersionChangesOnlyWithTheConfiguration(): void
    {
        $first = $this->get()['settings_version'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first);
        $this->assertSame($first, $this->get()['settings_version'], 'nothing changed');

        $this->config->setGlobalConfig('time_up_action', 'logoff');

        $this->assertNotSame($first, $this->get()['settings_version']);
    }

    public function testAnUnknownActionNeverLogsAnybodyOff(): void
    {
        $this->config->setGlobalConfig('time_up_action', 'format-c');
        $this->config->setGlobalConfig('return_action', 'reboot');

        $r = $this->get();

        $this->assertSame(['time_up' => 'none', 'on_return' => 'none', 'total_limit_id' => null], $r['enforcement'], 'anything unknown is "none"');
        $this->config->setGlobalConfig('return_action', ' Shutdown ');
        $this->assertSame('shutdown', $this->get()['enforcement']['on_return'], 'case and spaces do not matter');
    }

    public function testConfiguredValuesOverrideDefaults(): void
    {
        $this->config->setGlobalConfig('grace_period_seconds', '45');
        $this->config->setGlobalConfig('warn_seconds', 'abc');
        $this->config->setGlobalConfig('ignore_process', 'foo.exe');
        $this->config->setGlobalConfig('ignore_process2', ' bar.exe ');
        $this->config->setGlobalConfig('watch_process1', ' a=b.exe = My Title ');
        $this->config->setGlobalConfig('watch_process2', 'noequals');
        $this->config->setGlobalConfig('minutes_day', '60');

        $r = $this->get();

        $this->assertSame(45, $r['settings']['grace_period_seconds']);
        $this->assertSame(300, $r['settings']['warn_seconds']);
        $this->assertSame(['foo.exe', 'bar.exe'], $r['ignore_processes']);
        $this->assertSame([['process' => 'a=b.exe', 'title' => 'My Title']], $r['watch_processes']);
        $this->assertArrayNotHasKey('minutes_day', $r['settings']);
    }

    public function testMissingSidIsRejected(): void
    {
        $r = $this->get('');

        $this->assertSame(400, $r['status']);
        $this->assertSame('invalid_request', $r['error']['code']);
        $this->assertSame(['sid'], $r['error']['details']['fields']);
    }

    public function testDeviceWithAChildGetsTheirOverridesAndIsMapped(): void
    {
        $this->connection->insert('users', ['id' => 'kevin']);
        $this->config->setGlobalConfig('grace_period_seconds', '45');
        $this->config->setUserConfig('kevin', 'grace_period_seconds', '99');

        $r = $this->get('sid=S-1-5-21-1-2-3-1001', 'kevin');

        $this->assertSame(['status' => 'mapped'], $r['account']);
        $this->assertSame(99, $r['settings']['grace_period_seconds']);
    }

    public function testDeviceWithoutAChildIsUnassignedWithGlobalValues(): void
    {
        $this->config->setGlobalConfig('grace_period_seconds', '45');

        $r = $this->get();

        $this->assertSame(['status' => 'unassigned', 'default_limit' => ['daily_seconds' => 1800]], $r['account']);
        $this->assertSame(45, $r['settings']['grace_period_seconds']);
    }

    public function testUnassignedAccountGetsTheConfiguredDailyAllowance(): void
    {
        $this->config->setGlobalConfig('unassigned_daily_minutes', '45');

        $this->assertSame(2700, $this->get()['account']['default_limit']['daily_seconds']);

        $this->config->setGlobalConfig('unassigned_daily_minutes', '0');
        $this->assertSame(0, $this->get()['account']['default_limit']['daily_seconds']);
    }

    public function testInvalidAllowanceFallsBackToTheConservativeDefault(): void
    {
        foreach (['', 'abc', '-5', '1.5'] as $bad) {
            $this->config->setGlobalConfig('unassigned_daily_minutes', $bad);
            $this->assertSame(1800, $this->get()['account']['default_limit']['daily_seconds'], "value '$bad'");
        }
    }

    public function testMappedAndUntrackedAccountsCarryNoDefaultLimit(): void
    {
        $this->connection->insert('users', ['id' => 'kevin']);
        $mapped = $this->get('sid=S-1', 'kevin');

        $this->assertSame(['status' => 'mapped'], $mapped['account']);
    }
}
