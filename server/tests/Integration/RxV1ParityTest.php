<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\Response;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Zieren\WYT\Application\Action\PostRxAction;
use Zieren\WYT\Application\Action\V1\PostRxV1Action;
use Zieren\WYT\Application\Service\RecordActivityService;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Application\Service\UserManagementService;
use Zieren\WYT\Domain\Entity\ActivityClass;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Domain\Entity\Limit;
use Zieren\WYT\Domain\Service\ClassificationService;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Domain\Service\TimeCalculationService;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassificationRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassLimitMappingRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoLimitRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoOverrideRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager;
use Zieren\WYT\Infrastructure\Persistence\PdoUserRepository;

/**
 * P2-2.4: the JSON round trip of POST /v1/rx carries the same information as the legacy
 * POST /rx text for the same fixture.
 */
final class RxV1ParityTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private PostRxAction $legacy;
    private PostRxV1Action $v1;
    private int $totalLimitId;
    private int $gamesLimitId;
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-09-11 12:00:00'));
        $config = new PdoConfigRepository($this->connection);
        $mapping = new PdoClassLimitMappingRepository($this->connection);
        $users = new PdoUserRepository($this->connection);
        $limits = new PdoLimitRepository($this->connection);
        $transactions = new PdoTransactionManager($this->connection);

        $dispatcher = new \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher();
        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\UserCreated::class,
            new \Zieren\WYT\Application\Event\MapNewUserToAllClasses($mapping)
        );
        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\UserCreated::class,
            new \Zieren\WYT\Application\Event\ApplyTotalLimitDefaultConfig($config)
        );
        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\ClassCreated::class,
            new \Zieren\WYT\Application\Event\MapNewClassToTotalLimits($users, $mapping)
        );
        $userService = new UserManagementService($users, $limits, $transactions, $config, $dispatcher);
        $this->totalLimitId = $userService->addUser('u1');
        $config->setLimitConfig($this->totalLimitId, 'minutes_day', '60');

        $this->gamesLimitId = $limits->save(new Limit(0, 'u1', 'Games'));
        $config->setLimitConfig($this->gamesLimitId, 'minutes_day', '30');
        $classId = (new PdoClassRepository($this->connection))->save(new ActivityClass(0, 'Games'));
        $mapping->addMapping($classId, $this->totalLimitId);
        $mapping->addMapping($classId, $this->gamesLimitId);
        (new PdoClassificationRepository($this->connection))->save(new Classification(0, $classId, 0, 'minecraft'));

        $timeCalculation = new TimeCalculationService($this->clock, new SlotParser($this->clock));
        $activity = new PdoActivityRepository($this->connection);
        $rx = new RxService(
            $this->clock,
            new RecordActivityService(
                $this->clock,
                new ClassificationService(new PdoClassificationRepository($this->connection), $mapping),
                $activity,
                $users,
                $config,
                $transactions
            ),
            $timeCalculation,
            $activity,
            $config,
            $limits,
            new PdoOverrideRepository($this->connection)
        );
        $this->device = (new PdoDeviceRepository($this->connection))
            ->add(new Device(null, 'pc', null, 'u1', 1));
        $this->legacy = new PostRxAction($rx);
        $this->v1 = new PostRxV1Action(
            $rx,
            $this->clock,
            new \Zieren\WYT\Application\Service\DeviceAccountService(
                new \Zieren\WYT\Infrastructure\Persistence\PdoDeviceAccountRepository($this->connection),
                new PdoDeviceRepository($this->connection),
                $this->clock
            ),
            new \Zieren\WYT\Application\Service\RxBatchService(
                $this->clock,
                $rx,
                new RecordActivityService(
                    $this->clock,
                    new ClassificationService(new PdoClassificationRepository($this->connection), $mapping),
                    $activity,
                    $users,
                    $config,
                    $transactions
                ),
                $activity,
                $users,
                new \Zieren\WYT\Infrastructure\Persistence\PdoBatchKeyStore($this->connection),
                $transactions,
                PostRxV1Action::DEFAULT_MAX_AGE_SECONDS
            ),
            new \Zieren\WYT\Application\Service\DeviceConfigService(
                new \Zieren\WYT\Application\Service\ClientConfigService($config),
                $limits
            )
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private function post(array $body): array
    {
        $response = ($this->v1)(
            (new ServerRequest('POST', '/v1/rx'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create(json_encode($body, JSON_THROW_ON_ERROR))),
            new Response()
        );
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<int, array{int, string[]}> $samples [ts offset from now, titles]
     * @return array<string, mixed>
     */
    private function batchBody(string $key, array $samples): array
    {
        $now = $this->clock->now()->getTimestamp();
        return [
            'account' => ['sid' => 'S-1-5-21-1-2-3-1001', 'name' => 'u1'],
            'last_error' => '',
            'idempotency_key' => $key,
            'samples' => array_map(fn (array $s): array => [
                'ts' => $now + $s[0],
                'windows' => array_map(fn (string $t): array => ['title' => $t, 'hostname' => null, 'process' => 'a.exe'], $s[1]),
            ], $samples),
        ];
    }

    private function activityRows(): int
    {
        return (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM activity')['c'];
    }

    private function totalRemaining(array $json): int
    {
        foreach ($json['limits'] as $limit) {
            if ($limit['id'] === $this->totalLimitId) {
                return $limit['remaining_seconds'];
            }
        }
        $this->fail('total limit missing');
    }

    public function testBatchRecordsEverySampleAtItsOwnTimestamp(): void
    {
        $samples = [[-90, ['Notepad']], [-75, ['Notepad']], [-60, ['Notepad']], [-45, ['Minecraft']], [0, ['Minecraft']]];
        [$status, $json] = $this->post($this->batchBody('batch-key-0000001', $samples));

        $this->assertSame(200, $status);
        $this->assertSame(
            ['id' => 'batch-key-0000001', 'accepted' => 5, 'skipped' => 0, 'duplicate' => false],
            $json['batch']
        );
        $this->assertCount(1, $json['windows']);
        $this->assertContains($this->gamesLimitId, $json['windows'][0]['limit_ids']);
        // 90 seconds of activity were counted, not one instant.
        $this->assertSame(3600 - 90, $this->totalRemaining($json));
    }

    public function testReplayedBatchIsNotCountedTwice(): void
    {
        $body = $this->batchBody('batch-key-0000002', [[-30, ['Notepad']], [-15, ['Notepad']], [0, ['Notepad']]]);
        [, $first] = $this->post($body);
        $rows = $this->activityRows();
        $remaining = $this->totalRemaining($first);
        $this->assertSame(3600 - 30, $remaining);

        // The client lost the response and retries later with the same key.
        $this->clock->advance(20);
        [$status, $second] = $this->post($body);

        $this->assertSame(200, $status);
        $this->assertSame(
            ['id' => 'batch-key-0000002', 'accepted' => 0, 'skipped' => 0, 'duplicate' => true],
            $second['batch']
        );
        $this->assertSame([], $second['windows']);
        $this->assertSame($rows, $this->activityRows());
        $this->assertSame($remaining, $this->totalRemaining($second));
    }

    public function testSamplesOlderThanRecordedActivityAreSkipped(): void
    {
        $this->post($this->batchBody('batch-key-0000003', [[-10, ['Notepad']], [0, ['Notepad']]]));

        [, $json] = $this->post($this->batchBody('batch-key-0000004', [[-120, ['Notepad']], [-60, ['Notepad']], [0, ['Notepad']]]));

        $this->assertSame(['id' => 'batch-key-0000004', 'accepted' => 1, 'skipped' => 2, 'duplicate' => false], $json['batch']);
    }

    public function testSampleAheadOfTheServerClockRejectsTheWholeBatch(): void
    {
        [$status, $json] = $this->post($this->batchBody('batch-key-0000005', [[-30, ['Notepad']], [121, ['Notepad']]]));

        $this->assertSame(400, $status);
        $this->assertSame('clock_skew', $json['error']['code']);
        $this->assertSame('samples[1].ts', $json['error']['details']['field']);
        $this->assertSame($this->clock->now()->getTimestamp(), $json['error']['details']['server_time']);
        $this->assertSame(0, $this->activityRows());
        // Nothing was claimed: the corrected batch is accepted with the same key.
        [$status, $json] = $this->post($this->batchBody('batch-key-0000005', [[-30, ['Notepad']], [120, ['Notepad']]]));
        $this->assertSame(200, $status);
        $this->assertFalse($json['batch']['duplicate']);
    }

    public function testSampleOlderThanTheMaximumAgeRejectsTheBatch(): void
    {
        [$status, $json] = $this->post($this->batchBody(
            'batch-key-0000006',
            [[-PostRxV1Action::DEFAULT_MAX_AGE_SECONDS - 1, ['Notepad']]]
        ));

        $this->assertSame(400, $status);
        $this->assertSame('sample_too_old', $json['error']['code']);
    }

    public function testSamePatternKeyOfAnotherDeviceIsIndependent(): void
    {
        $store = new \Zieren\WYT\Infrastructure\Persistence\PdoBatchKeyStore($this->connection);
        $this->assertTrue($store->claim(1, 'same-key-0000000x', 2000, 1000));
        $this->assertTrue($store->claim(2, 'same-key-0000000x', 2000, 1000));
        $this->assertFalse($store->claim(1, 'same-key-0000000x', 2000, 1001));
        // Expired keys are purged, so the key can be claimed again.
        $this->assertTrue($store->claim(1, 'same-key-0000000x', 4000, 2001));
    }

    public function testInvalidBatchBodiesListTheFields(): void
    {
        [$status, $json] = $this->post([
            'account' => ['sid' => 'S-1', 'name' => 'u1'],
            'last_error' => '',
            'idempotency_key' => 'short',
            'windows' => [],
            'samples' => [['ts' => 'x', 'windows' => [['title' => 'a']]]],
        ]);

        $this->assertSame(400, $status);
        $this->assertSame(
            ['idempotency_key', 'windows', 'samples[0].ts', 'samples[0].windows[0].hostname', 'samples[0].windows[0].process'],
            $json['error']['details']['fields']
        );
    }

    public function testJsonRoundTripMatchesLegacyText(): void
    {
        $titles = ['Minecraft 1.21', 'Notepad', 'minecraft again'];
        $hosts = [null, null, 'example.org'];

        $legacyBody = "u1\n\n" . implode("\n", array_map(
            fn ($t, $h) => $t . ($h === null ? '' : "\t" . $h),
            $titles,
            $hosts
        ));
        $legacyResponse = ($this->legacy)(
            (new ServerRequest('POST', '/rx'))->withBody(Stream::create($legacyBody)),
            new Response()
        );

        $windows = [];
        foreach ($titles as $i => $title) {
            $windows[] = ['title' => $title, 'hostname' => $hosts[$i], 'process' => 'app' . $i . '.exe'];
        }
        $v1Response = ($this->v1)(
            (new ServerRequest('POST', '/v1/rx'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create(json_encode([
                'account' => ['sid' => 'S-1-5-21-1-2-3-1001', 'name' => 'u1'],
                'last_error' => '',
                'windows' => $windows,
            ], JSON_THROW_ON_ERROR))),
            new Response()
        );

        $this->assertSame(200, $v1Response->getStatusCode());
        $this->assertStringStartsWith('application/json', $v1Response->getHeaderLine('Content-Type'));
        $json = json_decode((string) $v1Response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        [$limitLines, $windowLines] = explode("\n\n", (string) $legacyResponse->getBody(), 2) + [1 => ''];
        $expectedLimits = [];
        foreach (explode("\n", $limitLines) as $line) {
            [$id, $locked, $current, $total, $cur, $next, $name] = explode(';', $line);
            $expectedLimits[] = [
                'id' => (int) $id,
                'name' => $name,
                'locked' => $locked === '1',
                'remaining_seconds' => (int) $current,
                'total_seconds' => (int) $total,
                'current_slot' => $cur === '' ? null : array_combine(['from', 'to'], explode('-', $cur)),
                'next_slot' => $next === '' ? null : array_combine(['from', 'to'], explode('-', $next)),
            ];
        }
        $expectedWindows = array_map(
            fn (string $l) => ['limit_ids' => $l === '' ? [] : array_map('intval', explode(',', $l))],
            explode("\n", $windowLines)
        );

        $this->assertSame($expectedLimits, $json['limits']);
        $this->assertSame($expectedWindows, $json['windows']);
        $this->assertSame($this->clock->now()->getTimestamp(), $json['server_time']);
        $this->assertSame(['status' => 'mapped'], $json['account']);
        $this->assertEqualsCanonicalizing(
            [$this->totalLimitId, $this->gamesLimitId],
            array_column($json['limits'], 'id')
        );
        $this->assertContains($this->gamesLimitId, $json['windows'][0]['limit_ids']);
        $this->assertNotContains($this->gamesLimitId, $json['windows'][1]['limit_ids']);
    }

    public function testInvalidBodyIsRejectedWithErrorCode(): void
    {
        $response = ($this->v1)(
            (new ServerRequest('POST', '/v1/rx'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create('{"windows":[]}')),
            new Response()
        );

        $this->assertSame(400, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['error'];
        $this->assertSame('invalid_request', $error['code']);
        $this->assertSame(['account.sid', 'account.name', 'last_error'], $error['details']['fields']);
    }
}
