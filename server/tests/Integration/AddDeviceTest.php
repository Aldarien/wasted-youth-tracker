<?php

namespace Zieren\WYT\Tests\Integration;

use InvalidArgumentException;
use Zieren\WYT\Application\Command\AddDeviceCommand;
use Zieren\WYT\Application\Command\AddDeviceHandler;
use Zieren\WYT\Application\Service\EnrollmentTokenService;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Infrastructure\Clock\SystemClock;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoEnrollmentTokenRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager;
use Zieren\WYT\Infrastructure\Persistence\PdoUserRepository;

final class AddDeviceTest extends IntegrationTestCase
{
    private PdoDeviceRepository $devices;
    private IssuedEnrollmentTokens $issued;
    private EnrollmentTokenService $tokens;
    private AddDeviceHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = new SystemClock();
        $this->devices = new PdoDeviceRepository($this->connection);
        $users = new PdoUserRepository($this->connection);
        $users->save(new User('kevin'));
        $this->tokens = new EnrollmentTokenService(new PdoEnrollmentTokenRepository($this->connection), $clock);
        $this->issued = new IssuedEnrollmentTokens();
        $this->handler = new AddDeviceHandler(
            $this->devices,
            $users,
            $this->tokens,
            $this->issued,
            new PdoTransactionManager($this->connection),
            $clock
        );
    }

    public function testCreatesAPendingDeviceAndIssuesAUsableTokenShownOnce(): void
    {
        ($this->handler)(new AddDeviceCommand('  Kevin PC ', 'kevin'));

        $issued = $this->issued->take();
        $this->assertNotNull($issued);
        $device = $this->devices->findById($issued['deviceId']);
        $this->assertSame('Kevin PC', $device?->name);
        $this->assertSame('kevin', $device?->defaultUserId);
        $this->assertSame(Device::STATUS_PENDING, $device?->status());
        $this->assertSame($issued['deviceId'], $this->tokens->redeem($issued['token']));
        $this->assertNull($this->issued->take(), 'the token can be taken only once');
    }

    public function testBlankChildMeansNoDefaultUser(): void
    {
        ($this->handler)(new AddDeviceCommand('pc', ''));

        $issued = $this->issued->take();
        $this->assertNotNull($issued);
        $this->assertNull($this->devices->findById($issued['deviceId'])?->defaultUserId);
    }

    public function testUnknownChildIsRejectedWithoutCreatingAnything(): void
    {
        try {
            ($this->handler)(new AddDeviceCommand('pc', 'ghost'));
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame([], $this->devices->all());
        $this->assertNull($this->issued->take());
    }

    public function testOverlongNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ($this->handler)(new AddDeviceCommand(str_repeat('x', 101)));
    }
}
