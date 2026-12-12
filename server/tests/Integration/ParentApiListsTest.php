<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Zieren\WYT\Application\Service\ActivityMinutesService;
use Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\ValueObject\WindowSource;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

final class ParentApiListsTest extends ParentApiTestCase
{
    private string $packageDir;

    protected function setUp(): void
    {
        $this->packageDir = sys_get_temp_dir() . '/wyt-api-' . bin2hex(random_bytes(4));
        mkdir($this->packageDir, 0777, true);
        $this->offerPackagesFrom($this->packageDir);
        parent::setUp(); // builds the app, which reads the environment above
    }

    protected function tearDown(): void
    {
        foreach (glob($this->packageDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->packageDir);
        unset($_ENV['CLIENT_MSI_DIR']);
        putenv('CLIENT_MSI_DIR');
        parent::tearDown();
    }

    private function offerPackagesFrom(string $directory): void
    {
        $_ENV['CLIENT_MSI_DIR'] = $directory;
        putenv('CLIENT_MSI_DIR=' . $directory);
    }

    public function testFreshInstallGivesEmptyLists(): void
    {
        $this->assertSame(['recent' => [], 'unclassified' => [], 'sites' => []], $this->get('/activity'));
        // A new database already has "Default" with the pattern that catches everything.
        $catchAll = ['id' => 1, 'kind' => 'title', 'regex' => '()', 'priority' => -2147483648, 'usable' => true];
        $this->assertSame(
            ['activities' => [['id' => 1, 'name' => 'Default', 'patterns' => [$catchAll], 'limits' => []]]],
            $this->get('/activities')
        );
        $this->assertSame(
            ['days' => null, 'next_cutoff' => null, 'last_run_at' => null, 'last_cutoff' => null],
            $this->get('/settings')['retention']
        );
        $this->assertSame(
            ['devices' => [], 'unassigned_accounts' => [], 'client_package' => null],
            $this->get('/devices')
        );
    }

    public function testActivityListsRecentUnclassifiedAndSites(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $this->addChild('ana');
        $device = $this->service(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1));
        $activity = new PdoActivityRepository($this->connection);
        $activity->save(new ActivityRecord(
            'ana',
            $now - 780,
            $now - 780,
            $now - 60,
            1,
            'Level 1 - Blockcraft',
            null,
            (int) $device->id,
            WindowSource::of('blockcraft.exe', 'C:\\Games\\blockcraft.exe')
        ));
        $activity->save(new ActivityRecord(
            'ana',
            $now - 1000,
            $now - 1000,
            $now - 800,
            1,
            'Cats - Browser',
            'video.example',
            (int) $device->id,
            WindowSource::of('browser.exe', null, 'https://video.example/cats')
        ));
        $game = ['process' => 'blockcraft.exe', 'path' => 'C:\\Games\\blockcraft.exe', 'url' => null];
        $browser = ['process' => 'browser.exe', 'path' => null, 'url' => 'https://video.example/cats'];

        $data = $this->get('/activity');

        $this->assertSame(
            [
                [
                    'child' => 'ana',
                    'from' => $now - 780,
                    'to' => $now - 60,
                    'class' => 'Default',
                    'title' => 'Level 1 - Blockcraft',
                    'site' => null,
                    'device' => 'Study PC',
                ] + $game,
                [
                    'child' => 'ana',
                    'from' => $now - 1000,
                    'to' => $now - 800,
                    'class' => 'Default',
                    'title' => 'Cats - Browser',
                    'site' => 'video.example',
                    'device' => 'Study PC',
                ] + $browser,
            ],
            $data['recent']
        );
        $this->assertSame(
            [
                [
                    'child' => 'ana',
                    'app' => 'Blockcraft',
                    'seconds' => 720,
                    'title' => 'Level 1 - Blockcraft',
                    'titles' => ['Level 1 - Blockcraft'],
                    'last_seen_at' => $now - 60,
                    'devices' => ['Study PC'],
                    'programs' => [$game],
                ],
                [
                    'child' => 'ana',
                    'app' => 'Browser',
                    'seconds' => 200,
                    'title' => 'Cats - Browser',
                    'titles' => ['Cats - Browser'],
                    'last_seen_at' => $now - 800,
                    'devices' => ['Study PC'],
                    'programs' => [$browser],
                ],
            ],
            $data['unclassified']
        );
        $this->assertSame(
            [[
                'child' => 'ana',
                'site' => 'video.example',
                'seconds' => 200,
                'last_seen_at' => $now - 800,
                'devices' => ['Study PC'],
                'programs' => [$browser],
            ]],
            $data['sites']
        );
    }

    public function testActivitiesCarryPatternsAndTheLimitsTheyCountAgainst(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $limit = $this->service(LimitManagementServiceInterface::class)->addLimit('ana', 'Fun');
        $games = $this->service(ClassManagementServiceInterface::class)->addClass('Games');
        $this->service(MappingManagementServiceInterface::class)->addMapping($games, $limit);
        $rules = $this->service(ClassificationManagementServiceInterface::class);
        $title = $rules->addClassification($games, 5, 'Blockcraft');
        $site = $rules->addSite($games, 'blockcraft.example');
        // A pattern saved before patterns were checked.
        $this->connection->insert('classification', [
            'class_id' => $games,
            'priority' => 0,
            're' => '(',
            'kind' => 'title',
        ]);
        $broken = $this->connection->insertId();
        $limits = $this->service(LimitRepositoryInterface::class);
        $anaTotal = $limits->findTotalLimitForUser('ana');
        $benTotal = $limits->findTotalLimitForUser('ben');
        $this->assertNotNull($anaTotal);
        $this->assertNotNull($benTotal);

        $activities = array_column($this->get('/activities')['activities'], null, 'name');

        $this->assertSame(
            [
                'id' => $games,
                'name' => 'Games',
                'patterns' => [
                    ['id' => $title, 'kind' => 'title', 'regex' => 'Blockcraft', 'priority' => 5, 'usable' => true],
                    ['id' => $broken, 'kind' => 'title', 'regex' => '(', 'priority' => 0, 'usable' => false],
                    [
                        'id' => $site,
                        'kind' => 'site',
                        'regex' => 'blockcraft.example',
                        'priority' => 0,
                        'usable' => true,
                    ],
                ],
                'limits' => [
                    $this->limitEntry($anaTotal->id, 'ana', $anaTotal->name, null, false),
                    $this->limitEntry($limit, 'ana', 'Fun', null, false),
                    $this->limitEntry($benTotal->id, 'ben', $benTotal->name, null, false),
                ],
            ],
            $activities['Games']
        );
        $defaultLimits = $activities['Default']['limits'];
        $this->assertSame(
            [$anaTotal->id, $benTotal->id],
            array_column(array_filter($defaultLimits, static fn (array $l): bool => $l['counted']), 'limit_id')
        );
        $this->assertSame(
            [$anaTotal->id, $limit, $benTotal->id],
            array_column($defaultLimits, 'limit_id'),
            'every limit is listed, the ones the activity does not count too'
        );
        $this->assertSame($this->limitEntry($limit, 'ana', 'Fun', null, false, false), array_values(array_filter($defaultLimits, static fn (array $l): bool => $l['limit_id'] === $limit))[0]);
    }

    public function testActivitiesShowTheDailyMinutesAndWhichLimitIsTheActivitysOwn(): void
    {
        $this->addChild('kevin');
        $games = $this->service(ClassManagementServiceInterface::class)->addClass('Games');
        $this->service(ActivityMinutesService::class)->set('kevin', $games, 60);
        $total = $this->service(LimitRepositoryInterface::class)->findTotalLimitForUser('kevin');
        $this->assertNotNull($total);

        $activities = array_column($this->get('/activities')['activities'], null, 'name');

        $entries = array_column($activities['Games']['limits'], null, 'name');
        $this->assertSame(60, $entries['Games']['minutes_day']);
        $this->assertTrue($entries['Games']['own']);
        $this->assertFalse($entries[$total->name]['own']);
    }

    /** @return array<string, mixed> */
    private function limitEntry(int $id, string $child, string $name, ?int $minutes, bool $own, bool $counted = true): array
    {
        return ['limit_id' => $id, 'child' => $child, 'name' => $name, 'minutes_day' => $minutes, 'counted' => $counted, 'own' => $own];
    }

    public function testSettingsCarryGlobalAccessRetentionAndClientSettings(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $this->addChild('ana');
        $config = $this->service(ConfigRepositoryInterface::class);
        $blocked = AccessRule::keyFor('block', 'site', 'youtube.com');
        $config->setGlobalConfig($blocked, 'youtube.com');
        $config->setGlobalConfig('sample_interval_seconds', '20');
        $config->setGlobalConfig('unassigned_daily_minutes', '45');
        $config->setGlobalConfig('ignore_process_1', 'clock.exe');
        $config->setGlobalConfig('watch_process_1', 'game.exe=Game');
        $config->setUserConfig('ana', 'warn_seconds', '120');
        $retention = $this->service(RetentionServiceInterface::class);
        $retention->setRetentionDays(30);
        $retention->recordPrune((new DateTimeImmutable("@$now"))->modify('-40 days'));

        $settings = $this->get('/settings');

        $this->assertSame(
            ['global', 'access', 'unassigned_daily_minutes', 'retention', 'client'],
            array_keys($settings)
        );
        $this->assertSame(
            [
                ['key' => $blocked, 'value' => 'youtube.com'],
                ['key' => 'ignore_process_1', 'value' => 'clock.exe'],
                ['key' => 'retention.days', 'value' => '30'],
                ['key' => 'retention.last_cutoff', 'value' => (string) ($now - 40 * 86400)],
                ['key' => 'retention.last_run_at', 'value' => (string) $now],
                ['key' => 'sample_interval_seconds', 'value' => '20'],
                ['key' => 'total_limit_minutes_day', 'value' => '0'],
                ['key' => 'total_limit_name', 'value' => 'Total'],
                ['key' => 'unassigned_daily_minutes', 'value' => '45'],
                ['key' => 'watch_process_1', 'value' => 'game.exe=Game'],
            ],
            $settings['global']
        );
        $this->assertSame(
            [['key' => $blocked, 'pattern' => 'youtube.com', 'until' => null]],
            $settings['access']['lists']['block_site']
        );
        $this->assertSame(
            ['lists', 'only_allowed_sites', 'only_allowed_apps', 'time_up', 'on_return'],
            array_keys($settings['access'])
        );
        $this->assertSame(45, $settings['unassigned_daily_minutes']);
        $this->assertSame(
            [
                'days' => 30,
                'next_cutoff' => (new DateTimeImmutable('today 12:00'))->modify('-30 days')->getTimestamp(),
                'last_run_at' => $now,
                'last_cutoff' => $now - 40 * 86400,
            ],
            $settings['retention']
        );
        $this->assertSame(
            [
                'settings' => [
                    ['key' => 'sample_interval_seconds', 'value' => 20],
                    ['key' => 'grace_period_seconds', 'value' => 30],
                    ['key' => 'kill_after_seconds', 'value' => 10],
                    ['key' => 'offline_grace_period_seconds', 'value' => 60],
                    ['key' => 'warn_seconds', 'value' => 300],
                ],
                'ignore_processes' => ['clock.exe'],
                'watch_processes' => [['process' => 'game.exe', 'title' => 'Game']],
            ],
            $settings['client']
        );
    }

    public function testDevicesCarryAccounts(): void
    {
        $installer = $this->packageDir . '/wyt-9.0.0.msi';
        file_put_contents($installer, 'MSI');
        touch($installer, 1000000);
        $this->addChild('ana');
        $devices = $this->service(DeviceRepositoryInterface::class);
        $device = $devices->add(new Device(null, 'Study PC', 'KEY', null, 1, 2));
        $devices->touch((int) $device->id, 3, '8.0.0');
        $accounts = $this->service(DeviceAccountRepositoryInterface::class);
        $mine = $accounts->recordSighting((int) $device->id, 'S-1-5-21-1', 'ana-pc', 100);
        $accounts->assign((int) $mine->id, 'ana');
        $guest = $accounts->recordSighting((int) $device->id, 'S-1-5-21-2', 'guest', 200);
        $account = static fn (?int $id, string $sid, string $name, string $mode, ?string $child, int $at): array => [
            'account_id' => $id,
            'device_id' => $device->id,
            'sid' => $sid,
            'name' => $name,
            'mode' => $mode,
            'child' => $child,
            'first_seen_at' => $at,
            'last_seen_at' => $at,
            'device' => 'Study PC',
        ];
        $unassigned = $account($guest->id, 'S-1-5-21-2', 'guest', 'unassigned', null, 200);

        $data = $this->get('/devices');

        $this->assertSame(
            [
                'devices' => [[
                    'device_id' => $device->id,
                    'name' => 'Study PC',
                    'status' => 'active',
                    'child' => null,
                    'created_at' => 1,
                    'last_seen_at' => 3,
                    'client_version' => '8.0.0',
                    'outdated' => true,
                    'update' => 'available',
                    'update_version' => '9.0.0',
                    'uninstalled' => false,
                    'accounts' => [
                        $account($mine->id, 'S-1-5-21-1', 'ana-pc', 'tracked', 'ana', 100),
                        $unassigned,
                    ],
                ]],
                'unassigned_accounts' => [$unassigned],
                'client_package' => [
                    'file_name' => 'wyt-9.0.0.msi',
                    'version' => '9.0.0',
                    'size' => 3,
                    'modified_at' => 1000000,
                    'sha256' => hash('sha256', 'MSI'),
                    'kind' => 'msi',
                ],
            ],
            $data
        );
    }
}
