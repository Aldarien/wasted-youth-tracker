<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Exception\DeviceKeyAlreadyEnrolledException;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;

final class PdoDeviceRepositoryTest extends IntegrationTestCase
{
    private PdoDeviceRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new PdoDeviceRepository($this->connection);
    }

    private function pending(string $name = 'Kevin PC', ?string $user = null): Device
    {
        return $this->repository->add(new Device(null, $name, null, $user, 1700000000));
    }

    public function testAddRoundTripsAPendingDevice(): void
    {
        $saved = $this->pending();

        $this->assertNotNull($saved->id);
        $found = $this->repository->findById($saved->id);
        $this->assertEquals($saved, $found);
        $this->assertSame(Device::STATUS_PENDING, $found?->status());
        $this->assertNull($this->repository->findById(999));
    }

    public function testEnrollStoresKeyAndMakesDeviceActive(): void
    {
        $saved = $this->pending();
        $this->assertNotNull($saved->id);

        $this->repository->enroll($saved->id, 'KEY-1', 'IGNORED', 1700000100);

        $device = $this->repository->findByPublicKey('KEY-1');
        $this->assertNotNull($device);
        $this->assertSame($saved->id, $device->id);
        $this->assertSame('Kevin PC', $device->name);
        $this->assertSame(1700000100, $device->enrolledAt);
        $this->assertSame(Device::STATUS_ACTIVE, $device->status());
        $this->assertNull($this->repository->findByPublicKey('key-1'), 'keys are case sensitive');
    }

    public function testEnrollTakesReportedNameWhenParentLeftItBlank(): void
    {
        $saved = $this->pending('');
        $this->assertNotNull($saved->id);

        $this->repository->enroll($saved->id, 'KEY-1', 'KEVIN-PC', 5);

        $this->assertSame('KEVIN-PC', $this->repository->findById($saved->id)?->name);
    }

    public function testEnrollRejectsAKeyAlreadyInUse(): void
    {
        $a = $this->pending('a');
        $b = $this->pending('b');
        $this->assertNotNull($a->id);
        $this->assertNotNull($b->id);
        $this->repository->enroll($a->id, 'KEY-1', null, 5);

        $this->expectException(DeviceKeyAlreadyEnrolledException::class);
        $this->repository->enroll($b->id, 'KEY-1', null, 6);
    }

    public function testTouchAndRevoke(): void
    {
        $saved = $this->pending();
        $this->assertNotNull($saved->id);
        $this->repository->enroll($saved->id, 'KEY-1', null, 5);

        $this->repository->touch($saved->id, 77);
        $this->repository->revoke($saved->id, 80);
        $this->repository->revoke($saved->id, 90);

        $device = $this->repository->findById($saved->id);
        $this->assertSame(77, $device?->lastSeenAt);
        $this->assertSame(80, $device?->revokedAt, 'revoking twice keeps the first time');
        $this->assertSame(Device::STATUS_REVOKED, $device?->status());
        $this->assertTrue($device?->isRevoked());
    }

    public function testAllListsNewestFirstAndKeepsDefaultUser(): void
    {
        $this->connection->insert('users', ['id' => 'kevin']);
        $first = $this->pending('first', 'kevin');
        $second = $this->pending('second');

        $all = $this->repository->all();

        $this->assertSame([$second->id, $first->id], array_map(static fn (Device $d) => $d->id, $all));
        $this->assertSame('kevin', $all[1]->defaultUserId);
    }

    public function testDeletingTheUserClearsTheDefaultUser(): void
    {
        $this->connection->insert('users', ['id' => 'kevin']);
        $saved = $this->pending('pc', 'kevin');
        $this->assertNotNull($saved->id);

        $this->connection->delete('users', 'id = %s', 'kevin');

        $this->assertNull($this->repository->findById($saved->id)?->defaultUserId);
    }
}
