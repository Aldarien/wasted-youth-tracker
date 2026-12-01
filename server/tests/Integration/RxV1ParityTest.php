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
            )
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
