<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Infrastructure\Persistence\PdoNonceStore;

final class PdoNonceStoreTest extends IntegrationTestCase
{
    private PdoNonceStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new PdoNonceStore($this->connection);
    }

    public function testSecondUseWithinTheWindowIsAReplay(): void
    {
        $this->assertTrue($this->store->remember(1, 'AbC', 1300, 1000));
        $this->assertFalse($this->store->remember(1, 'AbC', 1300, 1001));
    }

    public function testNoncesAreScopedPerDeviceAndCaseSensitive(): void
    {
        $this->assertTrue($this->store->remember(1, 'AbC', 1300, 1000));
        $this->assertTrue($this->store->remember(2, 'AbC', 1300, 1000));
        $this->assertTrue($this->store->remember(1, 'abc', 1300, 1000));
    }

    public function testExpiredEntriesArePurgedAndNonceBecomesUsableAgain(): void
    {
        $this->store->remember(1, 'AbC', 1300, 1000);
        $this->store->remember(1, 'other', 1300, 1000);

        $this->assertTrue($this->store->remember(1, 'AbC', 2000, 1301));

        $this->assertSame(1, (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM request_nonces')['c']);
    }
}
