<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\UninstallCode;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoUninstallCodeRepository;

final class PdoUninstallCodeRepositoryTest extends IntegrationTestCase
{
    private function deviceId(): int
    {
        $device = (new PdoDeviceRepository($this->connection))->add(new Device(null, 'pc', null, null, 1));
        $this->assertNotNull($device->id);
        return $device->id;
    }

    public function testSaveFindFailureAndUseRoundTrip(): void
    {
        $id = $this->deviceId();
        $repository = new PdoUninstallCodeRepository($this->connection);
        $this->assertNull($repository->find($id));

        $repository->save(new UninstallCode($id, 'h1', 10, 20));
        $repository->recordFailure($id);
        $repository->recordFailure($id);
        $repository->markUsed($id, 15);
        $repository->markUsed($id, 99);

        $this->assertEquals(new UninstallCode($id, 'h1', 10, 20, 2, 15), $repository->find($id, true));
    }

    public function testSavingAgainReplacesAndResets(): void
    {
        $id = $this->deviceId();
        $repository = new PdoUninstallCodeRepository($this->connection);
        $repository->save(new UninstallCode($id, 'h1', 10, 20));
        $repository->recordFailure($id);
        $repository->markUsed($id, 12);

        $repository->save(new UninstallCode($id, 'h2', 30, 40));

        $this->assertEquals(new UninstallCode($id, 'h2', 30, 40, 0, null), $repository->find($id));
    }

    public function testRowsAreRemovedWithTheDeviceAndHashesAreCaseSensitive(): void
    {
        $id = $this->deviceId();
        $repository = new PdoUninstallCodeRepository($this->connection);
        $repository->save(new UninstallCode($id, str_repeat('a', 64), 1, 2));

        $this->assertSame(
            ['device_id', 'code_hash', 'created_at', 'expires_at', 'failed_attempts', 'used_at'],
            array_column($this->connection->query('SHOW COLUMNS FROM uninstall_codes'), 'Field')
        );
        $this->connection->delete('devices', 'id = %i', $id);
        $this->assertNull($repository->find($id));
    }
}
