<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

final class ParentApiChildTest extends ParentApiTestCase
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

    /** @return array<string, mixed> */
    private function child(string $path): array
    {
        return $this->json($this->apiGet($this->app, "/children/$path", $this->secret));
    }

    public function testChildWithLimitsAccessListsAccountsAndHistory(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $limits = $this->service(LimitManagementServiceInterface::class);
        $games = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $games, 'minutes_day', '10');
        $config = $this->service(ConfigRepositoryInterface::class);
        $blocked = AccessRule::keyFor('block', 'site', 'youtube.com');
        $config->setUserConfig('ana', 'warn_seconds', '120');
        $config->setUserConfig('ana', $blocked, 'youtube.com');
        $config->setUserConfig('ana', 'only_allowed_apps', '1');
        $config->setUserConfig('ana', 'time_up_action', 'lock');
        $config->setUserConfig('ana', 'return_action', 'logoff');
        $now = time();
        $device = $this->service(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1));
        $accounts = $this->service(DeviceAccountRepositoryInterface::class);
        $mine = $accounts->recordSighting((int) $device->id, 'S-1-5-21-1', 'ana-pc', $now);
        $accounts->assign((int) $mine->id, 'ana');
        $other = $accounts->recordSighting((int) $device->id, 'S-1-5-21-2', 'ben-pc', $now);
        $accounts->assign((int) $other->id, 'ben');
        (new PdoActivityRepository($this->connection))->save(new ActivityRecord(
            'ana',
            $now - 780,
            $now - 780,
            $now - 60,
            1,
            'Level 1 - Blockcraft',
            'blockcraft.example',
            (int) $device->id
        ));
        // The other child has something of every kind too: none of it may show up for this one.
        $config->setUserConfig('ben', 'warn_seconds', '300');
        $config->setUserConfig('ben', AccessRule::keyFor('block', 'site', 'ben.example'), 'ben.example');
        (new PdoActivityRepository($this->connection))->save(new ActivityRecord(
            'ben',
            $now - 600,
            $now - 600,
            $now - 30,
            1,
            'Ben only',
            'ben.example',
            (int) $device->id
        ));

        $child = $this->child('ana');

        $this->assertSame(
            ['id', 'status', 'limits', 'settings', 'access', 'accounts', 'history'],
            array_keys($child)
        );
        $this->assertSame('ana', $child['id']);
        $this->assertSame(['last_seen_at', 'live', 'now', 'client_error', 'limits'], array_keys($child['status']));
        $this->assertSame($now - 60, $child['status']['last_seen_at']);
        $this->assertContains($games, array_column($child['status']['limits'], 'limit_id'));

        $limitsById = array_column($child['limits'], null, 'limit_id');
        $this->assertCount(2, $limitsById);
        $this->assertSame(
            [
                'limit_id' => $games,
                'name' => 'Games',
                'is_total' => false,
                'settings' => [['key' => 'minutes_day', 'value' => '10']],
            ],
            $limitsById[$games]
        );
        unset($limitsById[$games]);
        $total = array_values($limitsById)[0];
        $this->assertTrue($total['is_total']);
        // What a new child's Total limit starts with (ApplyTotalLimitDefaultConfig).
        $this->assertSame([['key' => 'total_limit_minutes_day', 'value' => '0']], $total['settings']);

        $this->assertSame(
            [
                ['key' => $blocked, 'value' => 'youtube.com'],
                ['key' => 'only_allowed_apps', 'value' => '1'],
                ['key' => 'return_action', 'value' => 'logoff'],
                ['key' => 'time_up_action', 'value' => 'lock'],
                ['key' => 'warn_seconds', 'value' => '120'],
            ],
            $child['settings']
        );

        $this->assertSame(
            [
                'lists' => [
                    'block_site' => [['key' => $blocked, 'pattern' => 'youtube.com', 'until' => null]],
                    'allow_site' => [],
                    'block_app' => [],
                    'allow_app' => [],
                    'except_site' => [],
                    'except_app' => [],
                ],
                'only_allowed_sites' => false,
                'only_allowed_apps' => true,
                'time_up' => 'lock',
                'on_return' => 'logoff',
            ],
            $child['access']
        );

        $this->assertSame(
            [[
                'account_id' => $mine->id,
                'device_id' => $device->id,
                'sid' => 'S-1-5-21-1',
                'name' => 'ana-pc',
                'mode' => 'tracked',
                'child' => 'ana',
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'device' => 'Study PC',
            ]],
            $child['accounts']
        );

        $date = $this->service(Clock::class)->now()->setTimestamp($now - 780)->format('Y-m-d');
        $this->assertSame(
            [
                'page' => 1,
                'has_older' => false,
                'days' => [[
                    'date' => $date,
                    'entries' => [[
                        'from' => $now - 780,
                        'to' => $now - 60,
                        'class' => 'Default',
                        'title' => 'Level 1 - Blockcraft',
                        'site' => 'blockcraft.example',
                        'device' => 'Study PC',
                        'process' => null,
                        'path' => null,
                        'url' => null,
                    ]],
                ]],
            ],
            $child['history']
        );
    }

    public function testChildWithNothingRecordedHasEmptyLists(): void
    {
        $this->addChild('ana');

        $child = $this->child('ana');

        $this->assertSame([], $child['settings']);
        $this->assertSame([], $child['accounts']);
        $this->assertSame(['page' => 1, 'has_older' => false, 'days' => []], $child['history']);
    }

    public function testUnknownChildIsNotFound(): void
    {
        $this->addChild('ana');

        foreach (['nobody', 'ANA'] as $id) {
            $response = $this->apiGet($this->app, "/children/$id", $this->secret);

            $this->assertSame(404, $response->getStatusCode(), $id);
            $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('not_found', $body['error']['code']);
        }
    }

    public function testNameWithSpaceAndAccentsIsFound(): void
    {
        $this->addChild('Ana María');

        $this->assertSame('Ana María', $this->child('Ana%20Mar%C3%ADa')['id']);
    }

    public function testHistoryPageIsClampedAndArrayParameterIgnored(): void
    {
        $this->addChild('ana');

        foreach (['history=0', 'history=-3', 'history[]=2'] as $query) {
            $this->assertSame(1, $this->child("ana?$query")['history']['page'], $query);
        }
        $this->assertSame(2, $this->child('ana?history=2')['history']['page']);
    }
}
