<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\EnrollmentTokenService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\EnrollmentToken;
use Zieren\WYT\Infrastructure\Clock\SystemClock;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoEnrollmentTokenRepository;

final class PdoEnrollmentTokenRepositoryTest extends IntegrationTestCase
{
    public function testRoundTripAndBurn(): void
    {
        $device = (new PdoDeviceRepository($this->connection))->add(new Device(null, 'pc', null, null, 1));
        $this->assertNotNull($device->id);
        $repository = new PdoEnrollmentTokenRepository($this->connection);
        $repository->add(new EnrollmentToken('h1', $device->id, 10, 20));

        $this->assertEquals(new EnrollmentToken('h1', $device->id, 10, 20, null), $repository->findByHash('h1'));
        $this->assertNull($repository->findByHash('H1'), 'hashes compare case sensitively');

        $repository->markUsed('h1', 15);
        $repository->markUsed('h1', 99);

        $this->assertSame(15, $repository->findByHash('h1', true)?->usedAt);
    }

    public function testServiceRedeemsAgainstTheDatabaseOnce(): void
    {
        $device = (new PdoDeviceRepository($this->connection))->add(new Device(null, 'pc', null, null, 1));
        $this->assertNotNull($device->id);
        $service = new EnrollmentTokenService(new PdoEnrollmentTokenRepository($this->connection), new SystemClock());

        $token = $service->issue($device->id);

        $this->assertSame($device->id, $service->redeem($token));
        $this->expectException(\Zieren\WYT\Domain\Exception\EnrollmentTokenException::class);
        $service->redeem($token);
    }
}
