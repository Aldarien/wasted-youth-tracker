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
            new ClientConfigService($this->config),
            $clock,
            new DeviceAccountService(new PdoDeviceAccountRepository($this->connection), $this->devices, $clock)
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
