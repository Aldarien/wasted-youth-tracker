<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Persistence\PdoAuditLog;
use Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository;

final class PdoAuditLogTest extends WebTestCase
{
    public function testRecordsAndListsNewestFirstWithParentName(): void
    {
        $parent = $this->createParent('mum');
        $log = new PdoAuditLog($this->connection);
        $log->record((int) $parent->id, 'AddUserCommand', 'kid', '{"userId":"kid"}', 100);
        $log->record(null, 'PruneCommand', '', '{}', 200);

        $entries = $log->latest(50);

        $this->assertCount(2, $entries);
        $this->assertSame('PruneCommand', $entries[0]->action);
        $this->assertNull($entries[0]->parentId);
        $this->assertNull($entries[0]->parentName);
        $this->assertSame('mum', $entries[1]->parentName);
        $this->assertSame('kid', $entries[1]->subject);
        $this->assertSame(100, $entries[1]->createdAt);
    }

    public function testLatestHonoursTheLimit(): void
    {
        $log = new PdoAuditLog($this->connection);
        for ($i = 1; $i <= 5; $i++) {
            $log->record(null, 'Action' . $i, '', '', $i);
        }

        $entries = $log->latest(2);

        $this->assertSame(['Action5', 'Action4'], array_map(static fn ($e) => $e->action, $entries));
    }

    public function testEntriesSurviveARemovedParent(): void
    {
        $parent = $this->createParent('mum');
        $log = new PdoAuditLog($this->connection);
        $log->record((int) $parent->id, 'AddUserCommand', 'kid', '', 1);
        $this->connection->rawQuery('DELETE FROM parents');

        $entries = $log->latest(10);

        $this->assertCount(1, $entries);
        $this->assertNull($entries[0]->parentName);
        $this->assertSame((int) $parent->id, $entries[0]->parentId);
    }

    public function testNamesTheTokenThatActed(): void
    {
        $parent = $this->createParent('mum');
        $token = (new PdoParentTokenRepository($this->connection))->add(
            new ParentToken(null, (int) $parent->id, 'laptop', TokenLevel::Daily, str_repeat('a', 64), 1, 9000)
        );
        $log = new PdoAuditLog($this->connection);

        $log->record((int) $parent->id, 'AddUserCommand', 'kid', '', 1, $token->id);

        $this->assertSame('laptop', $log->latest(1)[0]->tokenName);
    }

    public function testUpgradesAnAuditTableWithoutTheTokenColumn(): void
    {
        $this->connection->rawQuery('ALTER TABLE audit_log DROP COLUMN token_id');

        $this->initializer->initialize();
        (new PdoAuditLog($this->connection))->record(null, 'X', '', '', 1);

        $this->assertNull((new PdoAuditLog($this->connection))->latest(1)[0]->tokenName);
    }

    public function testInitializerIsRepeatableOnAnExistingDatabase(): void
    {
        $this->initializer->initialize();
        $this->initializer->initialize();

        $this->assertContains('audit_log', $this->connection->tableList());
    }
}
