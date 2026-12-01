<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Domain\Exception\ParentAlreadyExistsException;
use Zieren\WYT\Infrastructure\Persistence\PdoParentRepository;

final class PdoParentRepositoryTest extends IntegrationTestCase
{
    private PdoParentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new PdoParentRepository($this->connection);
    }

    public function testStartsEmpty(): void
    {
        $this->assertSame(0, $this->repository->count());
        $this->assertNull($this->repository->findByUsername('mum'));
        $this->assertNull($this->repository->findById(1));
    }

    public function testAddAssignsIdAndRoundTrips(): void
    {
        $saved = $this->repository->add(new ParentUser(null, 'mum', 'hash-1', 1700000000));

        $this->assertNotNull($saved->id);
        $this->assertSame(1, $this->repository->count());

        $byName = $this->repository->findByUsername('mum');
        $this->assertNotNull($byName);
        $this->assertSame($saved->id, $byName->id);
        $this->assertSame('hash-1', $byName->passwordHash);
        $this->assertSame(1700000000, $byName->createdAt);
        $this->assertEquals($byName, $this->repository->findById($saved->id));
    }

    public function testUsernameLookupIsCaseInsensitive(): void
    {
        $this->repository->add(new ParentUser(null, 'Mum', 'h', 1));

        $this->assertNotNull($this->repository->findByUsername('mum'));
    }

    public function testDuplicateUsernameIsRejected(): void
    {
        $this->repository->add(new ParentUser(null, 'mum', 'h', 1));

        $this->expectException(ParentAlreadyExistsException::class);
        $this->repository->add(new ParentUser(null, 'MUM', 'h2', 2));
    }

    public function testUpdatePasswordHash(): void
    {
        $saved = $this->repository->add(new ParentUser(null, 'mum', 'old', 1));
        $this->assertNotNull($saved->id);

        $this->repository->updatePasswordHash($saved->id, 'new');

        $this->assertSame('new', $this->repository->findById($saved->id)?->passwordHash);
    }
}
