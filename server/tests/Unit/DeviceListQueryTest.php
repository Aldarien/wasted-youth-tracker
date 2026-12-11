<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Entity\UninstallCode;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;

final class DeviceListQueryTest extends TestCase
{
    public function testRevokedDeviceWithAUsedUninstallCodeIsMarkedUninstalled(): void
    {
        $uninstallCodes = $this->createStub(UninstallCodeRepositoryInterface::class);
        $uninstallCodes->method('find')->willReturn(new UninstallCode(7, 'hash', 100, 200, 0, 150));

        $view = $this->query(
            [new Device(7, 'Laptop', 'key', null, 100, 110, 120, 160)],
            uninstallCodes: $uninstallCodes
        )->devices()[0];

        $this->assertTrue($view['uninstalled']);
    }

    public function testDeviceCarriesItsAccounts(): void
    {
        $accounts = $this->createStub(DeviceAccountRepositoryInterface::class);
        $accounts->method('findByDevice')->willReturn([$this->account(7, 'u1', DeviceAccount::MODE_TRACKED)]);

        $view = $this->query([new Device(7, 'Laptop', 'key', null, 100)], $accounts)->devices()[0];

        $this->assertSame('u1', $view['accounts'][0]['childId']);
    }

    public function testUnassignedAccountNamesItsDevice(): void
    {
        $accounts = $this->createStub(DeviceAccountRepositoryInterface::class);
        $accounts->method('findUnassigned')->willReturn([
            $this->account(7, null, DeviceAccount::MODE_UNASSIGNED),
            $this->account(99, null, DeviceAccount::MODE_UNASSIGNED),
        ]);
        $query = $this->query([new Device(7, 'Laptop', 'key', null, 100)], $accounts);

        $unassigned = $query->unassignedAccounts($query->devices());

        $this->assertSame(['Laptop', '(unknown device)'], array_column($unassigned, 'deviceName'));
    }

    public function testAChildsAccountsComeFromEveryDeviceAndNameIt(): void
    {
        $accounts = $this->createStub(DeviceAccountRepositoryInterface::class);
        $accounts->method('findByDevice')->willReturnCallback(fn (int $deviceId): array => [
            $this->account($deviceId, 'ana', DeviceAccount::MODE_TRACKED),
            $this->account($deviceId, 'ben', DeviceAccount::MODE_TRACKED),
            $this->account($deviceId, null, DeviceAccount::MODE_UNASSIGNED),
        ]);
        $query = $this->query(
            [new Device(7, 'Laptop', 'key', null, 100), new Device(8, 'Tower', 'key2', null, 100)],
            $accounts
        );

        $mine = $query->childAccounts($query->devices(), 'ana');

        $this->assertSame(['ana', 'ana'], array_column($mine, 'childId'));
        $this->assertSame(['Laptop', 'Tower'], array_column($mine, 'deviceName'));
    }

    /** @param list<Device> $devices */
    private function query(
        array $devices,
        ?DeviceAccountRepositoryInterface $accounts = null,
        ?UninstallCodeRepositoryInterface $uninstallCodes = null
    ): DeviceListQuery {
        $repository = $this->createStub(DeviceRepositoryInterface::class);
        $repository->method('all')->willReturn($devices);

        return new DeviceListQuery(
            $repository,
            $accounts ?? $this->createStub(DeviceAccountRepositoryInterface::class),
            $uninstallCodes ?? $this->createStub(UninstallCodeRepositoryInterface::class),
            new ClientPackageService('') // no installer directory: nothing on offer
        );
    }

    private function account(int $deviceId, ?string $childId, string $mode): DeviceAccount
    {
        return new DeviceAccount(1, $deviceId, 'S-1-5-21-1', 'kid', $childId, $mode, 100, 110);
    }
}
