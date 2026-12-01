<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\DeviceAccountService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\InMemoryDeviceAccountRepository;

final class DeviceAccountServiceTest extends TestCase
{
    private InMemoryDeviceAccountRepository $accounts;
    private FrozenClock $clock;
    /** @var list<int> */
    private array $cleared = [];
    private DeviceAccountService $service;

    protected function setUp(): void
    {
        $this->accounts = new InMemoryDeviceAccountRepository();
        $this->clock = new FrozenClock(new DateTimeImmutable('@1000'));
        $cleared = &$this->cleared;
        $devices = $this->createStub(DeviceRepositoryInterface::class);
        $devices->method('clearDefaultUser')->willReturnCallback(function (int $id) use (&$cleared): void {
            $cleared[] = $id;
        });
        $this->service = new DeviceAccountService($this->accounts, $devices, $this->clock);
    }

    private function device(?string $default = null, int $id = 1): Device
    {
        return new Device($id, 'pc', null, $default, 1);
    }

    public function testUnknownSidBecomesAnUnassignedRow(): void
    {
        $account = $this->service->resolve($this->device(), 'S-1', 'kevin');

        $this->assertSame(DeviceAccount::MODE_UNASSIGNED, $account->mode);
        $this->assertNull($account->userId);
        $this->assertSame(1000, $account->firstSeenAt);
        $this->assertSame([], $this->cleared);
    }

    public function testKnownSidKeepsItsDecisionAndRefreshesLastSeenAndName(): void
    {
        $first = $this->service->resolve($this->device(), 'S-1', 'old');
        $this->accounts->assign((int) $first->id, 'kevin');
        $this->clock->advance(60);

        $again = $this->service->resolve($this->device(), 'S-1', 'new');

        $this->assertTrue($again->isTracked());
        $this->assertSame('kevin', $again->userId);
        $this->assertSame(1060, $again->lastSeenAt);
        $this->assertSame(1000, $again->firstSeenAt);
        $this->assertSame('new', $again->windowsName);
    }

    public function testSameSidOnAnotherDeviceIsADifferentAccount(): void
    {
        $a = $this->service->resolve($this->device(null, 1), 'S-1', 'kevin');
        $b = $this->service->resolve($this->device(null, 2), 'S-1', 'kevin');

        $this->assertNotSame($a->id, $b->id);
    }

    public function testLegacyDefaultChildIsClaimedByTheFirstSidOnly(): void
    {
        $device = $this->device('kevin');

        $first = $this->service->resolve($device, 'S-1', 'kevin');
        $second = $this->service->resolve($device, 'S-2', 'guest');

        $this->assertTrue($first->isTracked());
        $this->assertSame('kevin', $first->userId);
        $this->assertTrue($second->isUnassigned());
        $this->assertSame([1], $this->cleared);
    }

    public function testLegacyDefaultIsNotAppliedOnceTheDeviceAlreadyHasAccounts(): void
    {
        $this->service->resolve($this->device(), 'S-1', 'kevin');

        $late = $this->service->resolve($this->device('kevin'), 'S-2', 'lena');

        $this->assertTrue($late->isUnassigned());
        $this->assertSame([], $this->cleared);
    }
}
