<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Infrastructure\Http\AlertBanner;

final class AlertBannerTest extends TestCase
{
    private const ALERT = ['id' => 7, 'type' => 'limit_reached', 'message' => 'Limit.', 'created_at' => 100];

    public function testItAsksTheApiForTheBannerCapOncePerRequest(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->once())->method('openAlerts')->with(AlertCaps::BANNER)->willReturn([self::ALERT]);
        $banner = new AlertBanner(static fn (): ParentApi => $api);

        $this->assertSame([self::ALERT], $banner->alerts());
        $this->assertSame([self::ALERT], $banner->alerts(), 'the header and the toasts share one fetch');
    }

    public function testTheNextRequestAsksAgain(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->exactly(2))->method('openAlerts')->willReturnOnConsecutiveCalls([self::ALERT], []);
        $banner = new AlertBanner(static fn (): ParentApi => $api);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response());

        $banner->process(new ServerRequest('GET', '/'), $handler);
        $first = $banner->alerts();
        $banner->process(new ServerRequest('GET', '/'), $handler);

        $this->assertSame([self::ALERT], $first);
        $this->assertSame([], $banner->alerts());
    }

    public function testABrokenApiNeverTakesThePageDown(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->once())->method('openAlerts')->willThrowException(new \RuntimeException('no table'));
        $banner = new AlertBanner(static fn (): ParentApi => $api);

        $this->assertSame([], $banner->alerts());
        $this->assertSame([], $banner->alerts(), 'a failure is not retried within the request');
    }

    public function testBuildingTheBannerDoesNotReachForTheApi(): void
    {
        $asked = 0;
        $banner = new AlertBanner(static function () use (&$asked): ParentApi {
            $asked++;
            throw new \LogicException('not yet');
        });

        $this->assertSame(0, $asked);
        $this->assertSame([], $banner->alerts());
        $this->assertSame(1, $asked);
    }

    public function testAProviderThatFailsGivesTheSameGuardedEmptyAnswer(): void
    {
        $banner = new AlertBanner(static fn (): ParentApi => throw new \RuntimeException('graph broke'));

        $this->assertSame([], $banner->alerts());
    }
}
