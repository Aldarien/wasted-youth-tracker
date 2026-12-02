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

        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 30));

        $this->assertSame([], $this->alerts->unacknowledged());
        $rows = $this->connection->query('SELECT minutes FROM overrides WHERE user = %s AND limit_id = %i', 'kevin', (int) $limitId);
        $this->assertCount(1, $rows);
        $this->assertGreaterThanOrEqual(30, (int) $rows[0]['minutes']);

        $this->expectException(\InvalidArgumentException::class);
        $this->bus->dispatch(new ApproveTimeRequestCommand((int) $alert->id, 30));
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
