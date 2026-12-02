<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Infrastructure\Persistence\PdoAuditLog;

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

    public function testInitializerIsRepeatableOnAnExistingDatabase(): void
    {
        $this->initializer->initialize();
        $this->initializer->initialize();

        $this->assertContains('audit_log', $this->connection->tableList());
    }
}
