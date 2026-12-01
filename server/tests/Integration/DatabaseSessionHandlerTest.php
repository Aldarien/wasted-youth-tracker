<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\DatabaseSessionHandler;

final class DatabaseSessionHandlerTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private DatabaseSessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new DateTimeImmutable('@1000000'));
        $this->handler = new DatabaseSessionHandler($this->connection, $this->clock, 100);
    }

    public function testUnknownSessionReadsAsEmptyString(): void
    {
        $this->assertSame('', $this->handler->read('nope'));
        $this->assertFalse($this->handler->validateId('nope'));
    }

    public function testWriteThenReadRoundTripsBinarySafeData(): void
    {
        $data = "parent_id|i:7;csrf_token|s:6:\"\u{00e9}\u{20ac}\0x\";";
        $this->assertTrue($this->handler->write('abc123', $data));
        $this->assertSame($data, $this->handler->read('abc123'));
        $this->assertTrue($this->handler->validateId('abc123'));
    }

    public function testWriteOverwritesTheSameId(): void
    {
        $this->handler->write('abc', 'one');
        $this->handler->write('abc', 'two');
        $this->assertSame('two', $this->handler->read('abc'));
        $this->assertSame(1, (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM sessions')['c']);
    }

    public function testIdsAreCaseSensitive(): void
    {
        $this->handler->write('AbC', 'upper');
        $this->assertSame('', $this->handler->read('abc'));
    }

    public function testExpiredSessionIsNotReturned(): void
    {
        $this->handler->write('abc', 'data');
        $this->clock->advance(101);
        $this->assertSame('', $this->handler->read('abc'));
        $this->assertFalse($this->handler->validateId('abc'));
    }

    public function testUpdateTimestampExtendsTheLifetime(): void
    {
        $this->handler->write('abc', 'data');
        $this->clock->advance(90);
        $this->assertTrue($this->handler->updateTimestamp('abc', 'data'));
        $this->clock->advance(90);
        $this->assertSame('data', $this->handler->read('abc'));
    }

    public function testDestroyRemovesTheSession(): void
    {
        $this->handler->write('abc', 'data');
        $this->assertTrue($this->handler->destroy('abc'));
        $this->assertSame('', $this->handler->read('abc'));
    }

    public function testGcAndDeleteExpiredRemoveOnlyExpiredRows(): void
    {
        $this->handler->write('old', 'x');
        $this->clock->advance(60);
        $this->handler->write('new', 'y');
        $this->clock->advance(60); // old expired at +100, new lives until +160

        $this->assertSame(1, $this->handler->gc(100));
        $this->assertSame(['new'], array_column($this->connection->query('SELECT id FROM sessions'), 'id'));
        $this->assertSame(0, $this->handler->deleteExpired());
    }

    public function testMigrationListsTheSessionsTable(): void
    {
        $this->assertSame([], $this->initializer->missingTables());
        $this->connection->rawQuery('DROP TABLE sessions');
        $this->assertSame(['sessions'], $this->initializer->missingTables());
        $this->initializer->initialize();
        $this->assertSame([], $this->initializer->missingTables());
    }
}
