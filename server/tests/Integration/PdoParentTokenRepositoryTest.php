<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository;

final class PdoParentTokenRepositoryTest extends WebTestCase
{
    private PdoParentTokenRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new PdoParentTokenRepository($this->connection);
    }

    public function testStoresAndFindsByHashWithTheParentName(): void
    {
        $parent = $this->createParent('mum');
        $added = $this->repo->add(
            new ParentToken(null, (int) $parent->id, 'Mamá laptop', TokenLevel::Daily, str_repeat('a', 64), 100, 200)
        );

        $found = $this->repo->findByHash(str_repeat('a', 64));

        $this->assertNotNull($added->id);
        $this->assertSame($added->id, $found?->id);
        $this->assertSame((int) $parent->id, $found->parentId);
        $this->assertSame('Mamá laptop', $found->name);
        $this->assertSame(TokenLevel::Daily, $found->level);
        $this->assertSame(100, $found->createdAt);
        $this->assertSame(200, $found->expiresAt);
        $this->assertNull($found->lastUsedAt);
        $this->assertNull($found->revokedAt);
        $this->assertSame('mum', $this->repo->all()[0]->parentName);
        $this->assertNull($this->repo->findByHash(str_repeat('b', 64)));
    }

    public function testListsTheNewestFirst(): void
    {
        $parentId = (int) $this->createParent()->id;
        $this->addToken($parentId, 'newer', 'b', 120);
        $this->addToken($parentId, 'older', 'a', 100);
        $this->addToken($parentId, 'newest of the same second', 'c', 120);

        $names = array_map(static fn (ParentToken $token): string => $token->name, $this->repo->all());

        $this->assertSame(['newest of the same second', 'newer', 'older'], $names);
    }

    public function testRevokingAgainKeepsTheFirstTimeAndUnknownIdsAreIgnored(): void
    {
        $id = $this->addToken((int) $this->createParent()->id);

        $this->repo->revoke($id, 150);
        $this->repo->revoke($id, 160);
        $this->repo->revoke(999999, 160);

        $this->assertSame(150, $this->repo->all()[0]->revokedAt);
    }

    public function testTouchRecordsTheLastUse(): void
    {
        $id = $this->addToken((int) $this->createParent()->id);

        $this->repo->touch($id, 170);

        $this->assertSame(170, $this->repo->all()[0]->lastUsedAt);
    }

    public function testARemovedParentTakesTheirTokensWithThem(): void
    {
        $this->addToken((int) $this->createParent()->id);

        $this->connection->rawQuery('DELETE FROM parents');

        $this->assertSame([], $this->repo->all());
    }

    private function addToken(int $parentId, string $name = 'laptop', string $hashChar = 'a', int $createdAt = 100): int
    {
        return (int) $this->repo->add(new ParentToken(
            null,
            $parentId,
            $name,
            TokenLevel::Read,
            str_repeat($hashChar, 64),
            $createdAt,
            $createdAt + 100
        ))->id;
    }
}
