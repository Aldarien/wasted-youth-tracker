<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Zieren\WYT\Application\Action\V1\PostTimeRequestV1Action;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;

/** The child asks for more time (`POST /v1/time-request`); the parent gives minutes or says no. */
final class TimeRequestTest extends WebTestCase
{
    private const SID = 'S-1-5-21-1-2-3-1001';
    private const NOW = 1767225600;

    private \DI\Container $container;
    private PostTimeRequestV1Action $action;
    private AlertRepositoryInterface $alerts;
    private CommandBus $bus;
    private FrozenClock $clock;
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $this->container = $container;
        $this->clock = new FrozenClock(new DateTimeImmutable('@' . self::NOW));
        $container->set(Clock::class, $this->clock);
        $container->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->action = $container->get(PostTimeRequestV1Action::class);
        $this->alerts = $container->get(AlertRepositoryInterface::class);
        $this->bus = $container->get(CommandBus::class);
        $this->device = $container->get(DeviceRepositoryInterface::class)->add(new Device(null, 'pc', null, null, 1));
        $container->get(DeviceAccountRepositoryInterface::class)
            ->createTracked((int) $this->device->id, self::SID, 'kevin', 'kevin', self::NOW);
    }

    /** @return array<string, mixed> */
    private function ask(string $sid = self::SID, int $expect = 200): array
    {
        $body = json_encode(['account' => ['sid' => $sid, 'name' => 'kevin']], JSON_THROW_ON_ERROR);
        $response = ($this->action)(
            (new ServerRequest('POST', '/v1/time-request'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create($body)),
            new Response()
        );
        $this->assertSame($expect, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAnAskRaisesOneAlertForTheChild(): void
    {
        $this->assertSame(['status' => 'sent'], $this->ask());

        $open = $this->alerts->unacknowledged();
        $this->assertCount(1, $open);
        $this->assertSame(AlertType::TimeRequest, $open[0]->type);
        $this->assertStringContainsString('kevin', $open[0]->message);
    }

    public function testAskingAgainRightAwayRaisesNothingNewButLaterDoes(): void
    {
        $this->ask();
        $this->assertSame(['status' => 'already_sent'], $this->ask());
        $this->assertCount(1, $this->alerts->unacknowledged());

        $this->clock->advance(700);
        $this->assertSame(['status' => 'sent'], $this->ask());
        $this->assertCount(2, $this->alerts->unacknowledged());
    }

    public function testAnAccountNobodyIsMappedToHasNobodyToAsk(): void
    {
        $this->assertSame(['status' => 'not_tracked'], $this->ask('S-1-5-21-9-9-9-1999'));
        $this->assertSame([], $this->alerts->unacknowledged());
    }

    public function testABodyWithoutASidIsRefused(): void
    {
        $response = ($this->action)(
            (new ServerRequest('POST', '/v1/time-request'))
                ->withAttribute(DeviceAuthMiddleware::DEVICE_ATTRIBUTE, $this->device)
                ->withBody(Stream::create('{"account":{}}')),
            new Response()
        );
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testApprovingRaisesTodaysAllowanceAndClosesTheAlert(): void
    {
        $this->ask();
        $alert = $this->alerts->unacknowledged()[0];
        [, , $limitId] = explode(':', $alert->conditionKey);
        // More minutes only make sense for a limit that has daily minutes (otherwise they would restrict it).
        $this->container->get(ConfigRepositoryInterface::class)->setLimitConfig((int) $limitId, 'minutes_day', '30');

        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 30));

        $this->assertSame([], $this->alerts->unacknowledged());
        $rows = $this->connection->query('SELECT minutes FROM overrides WHERE user = %s AND limit_id = %i', 'kevin', (int) $limitId);
        $this->assertCount(1, $rows);
        $this->assertGreaterThanOrEqual(30, (int) $rows[0]['minutes']);

        $this->expectException(\InvalidArgumentException::class);
        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 30));
    }

    public function testTheMinutesGivenAreMinutesLeftAfterTheAllowanceWasUsedUp(): void
    {
        $container = $this->container;
        $this->ask();
        $alert = $this->alerts->unacknowledged()[0];
        [, , $limitId] = explode(':', $alert->conditionKey);
        $container->get(ConfigRepositoryInterface::class)->setLimitConfig((int) $limitId, 'minutes_day', '30');
        $rx = $container->get(RxService::class);

        // A sample every 30 seconds for half an hour: the allowance is used up.
        $answer = $rx->handle('kevin', '', ['Game']);
        for ($i = 0; $i < 60; $i++) {
            $this->clock->advance(30);
            $answer = $rx->handle('kevin', '', ['Game']);
        }
        $this->assertSame(0, $this->secondsLeft($answer, (int) $limitId));

        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 15));

        $this->assertSame(15 * 60, $this->secondsLeft($rx->handle('kevin', '', ['Game']), (int) $limitId));
    }

    public function testApprovingOutsideTheAllowedHoursOpensAWindowForTheMinutesGiven(): void
    {
        $container = $this->container;
        $this->ask();
        $alert = $this->alerts->unacknowledged()[0];
        [, , $limitId] = explode(':', $alert->conditionKey);
        $config = $container->get(ConfigRepositoryInterface::class);
        $config->setLimitConfig((int) $limitId, 'minutes_day', '30');
        $config->setLimitConfig((int) $limitId, 'times', '17:00-19:00');
        $rx = $container->get(RxService::class);

        $this->clock->advance(15 * 3600 + 50 * 60);
        $this->assertSame(0, $this->secondsLeft($rx->handle('kevin', '', ['Game']), (int) $limitId), 'before the window');

        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 15));

        $answer = $rx->handle('kevin', '', ['Game']);
        $this->assertSame(15 * 60, $this->secondsLeft($answer, (int) $limitId), 'the minutes given, from now');
        $rows = $this->connection->query('SELECT slots FROM overrides WHERE user = %s AND limit_id = %i', 'kevin', (int) $limitId);
        $this->assertSame('15:50-16:05, 17:00-19:00', $rows[0]['slots'], 'the day\'s windows keep the usual one');
    }

    private function secondsLeft(string $rxResponse, int $limitId): int
    {
        foreach (explode("\n", $rxResponse) as $line) {
            $parts = explode(';', $line);
            if ((int) $parts[0] === $limitId && count($parts) > 2) {
                return (int) $parts[2];
            }
        }
        $this->fail('The limit is not in the answer: ' . $rxResponse);
    }

    public function testTheMinutesAreBounded(): void
    {
        $this->ask();
        $alert = $this->alerts->unacknowledged()[0];

        $this->expectException(\InvalidArgumentException::class);
        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 100000));
    }

    public function testDismissAllLeavesTheRequestForTheParentToAnswer(): void
    {
        $this->ask();
        $this->alerts->raise(new \Zieren\WYT\Domain\Alert\Alert(null, AlertType::DeviceOffline, 'x', 'PC silent', self::NOW));

        $this->alerts->acknowledgeAll(self::NOW);

        $open = $this->alerts->unacknowledged();
        $this->assertCount(1, $open);
        $this->assertSame(AlertType::TimeRequest, $open[0]->type);
    }
}
