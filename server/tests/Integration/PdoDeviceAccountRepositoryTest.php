<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceAccountRepository;

final class PdoDeviceAccountRepositoryTest extends IntegrationTestCase
{
    private PdoDeviceAccountRepository $repository;
    private int $deviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new PdoDeviceAccountRepository($this->connection);
        $this->connection->insert('devices', ['name' => 'pc', 'created_at' => 1]);
        $this->deviceId = $this->connection->insertId();
        $this->connection->insert('users', ['id' => 'kevin']);
        $this->connection->insert('users', ['id' => 'lena']);
    }

    public function testFirstSightingCreatesAnUnassignedRow(): void
    {
        $account = $this->repository->recordSighting($this->deviceId, 'S-1-5-21-1', 'kevin-pc\\kevin', 100);

        $this->assertNotNull($account->id);
        $this->assertSame(DeviceAccount::MODE_UNASSIGNED, $account->mode);
        $this->assertNull($account->userId);
        $this->assertSame(100, $account->firstSeenAt);
        $this->assertSame(100, $account->lastSeenAt);
        $this->assertTrue($account->isUnassigned());
        $this->assertEquals($account, $this->repository->findById($account->id));
    }

    public function testLaterSightingsKeepOneRowAndRefreshLastSeenAndName(): void
    {
        $first = $this->repository->recordSighting($this->deviceId, 'S-1', 'old', 100);
        $again = $this->repository->recordSighting($this->deviceId, 'S-1', 'new', 250);
        $blank = $this->repository->recordSighting($this->deviceId, 'S-1', ' ', 300);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(100, $again->firstSeenAt);
        $this->assertSame(250, $again->lastSeenAt);
        $this->assertSame('new', $again->windowsName);
        $this->assertSame('new', $blank->windowsName);
        $this->assertSame(300, $blank->lastSeenAt);
        $this->assertCount(1, $this->repository->findByDevice($this->deviceId));
    }

    public function testSightingNeverChangesAnExistingDecision(): void
    {
        $account = $this->repository->recordSighting($this->deviceId, 'S-1', 'kevin', 100);
        $this->assertNotNull($account->id);
        $this->repository->assign($account->id, 'kevin');

        $seen = $this->repository->recordSighting($this->deviceId, 'S-1', 'kevin', 200);

        $this->assertSame(DeviceAccount::MODE_TRACKED, $seen->mode);
        $this->assertSame('kevin', $seen->userId);
    }

    public function testAssignUntrackAndUnassign(): void
    {
        $account = $this->repository->recordSighting($this->deviceId, 'S-1', 'kevin', 100);
        $this->assertNotNull($account->id);

        $this->repository->assign($account->id, 'lena');
        $mapped = $this->repository->findById($account->id);
        $this->assertTrue($mapped?->isTracked());
        $this->assertSame('lena', $mapped?->userId);

        $this->repository->markUntracked($account->id);
        $untracked = $this->repository->findById($account->id);
        $this->assertTrue($untracked?->isUntracked());
        $this->assertNull($untracked?->userId);

        $this->repository->assign($account->id, 'kevin');
        $this->repository->markUnassigned($account->id);
        $back = $this->repository->findById($account->id);
        $this->assertTrue($back?->isUnassigned());
        $this->assertNull($back?->userId);
    }

    public function testTheSameSidOnTwoDevicesIsTwoAccountsAndAChildMayHaveSeveral(): void
    {
        $this->connection->insert('devices', ['name' => 'laptop', 'created_at' => 1]);
        $other = $this->connection->insertId();

        $a = $this->repository->createTracked($this->deviceId, 'S-1', 'kevin', 'kevin', 100);
        $b = $this->repository->createTracked($other, 'S-1', 'kevin', 'kevin', 100);

        $this->assertNotSame($a->id, $b->id);
        $this->assertCount(1, $this->repository->findByDevice($other));
    }

    public function testCreateTrackedKeepsAnExistingRow(): void
    {
        $existing = $this->repository->recordSighting($this->deviceId, 'S-1', 'kevin', 100);

        $result = $this->repository->createTracked($this->deviceId, 'S-1', 'kevin', 'lena', 200);

        $this->assertSame($existing->id, $result->id);
        $this->assertTrue($result->isUnassigned());
    }

    public function testFindUnassignedListsWaitingAccountsOldestFirstIncludingOrphans(): void
    {
        $a = $this->repository->recordSighting($this->deviceId, 'S-A', 'a', 300);
        $this->repository->recordSighting($this->deviceId, 'S-B', 'b', 100);
        $c = $this->repository->recordSighting($this->deviceId, 'S-C', 'c', 200);
        $d = $this->repository->recordSighting($this->deviceId, 'S-D', 'd', 400);
        $this->assertNotNull($a->id);
        $this->assertNotNull($c->id);
        $this->assertNotNull($d->id);
        $this->repository->assign($c->id, 'kevin');
        $this->repository->markUntracked($a->id);
        $this->repository->assign($d->id, 'lena');
        $this->connection->delete('users', 'id = %s', 'lena'); // orphaned: tracked with no child

        $waiting = $this->repository->findUnassigned();

        $this->assertSame(['S-B', 'S-D'], array_map(fn (DeviceAccount $x): string => $x->windowsSid, $waiting));
        $this->assertTrue($waiting[1]->isUnassigned());
    }
}
