<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Infrastructure\Persistence\DatabaseInitializer;

final class SchemaTablesTest extends IntegrationTestCase
{
    /** `bin/migrate.php --check` only verifies what is listed. setUp initializes an empty database. */
    public function testEveryTableTheInitializerCreatesIsListed(): void
    {
        $this->assertEqualsCanonicalizing(DatabaseInitializer::TABLES, $this->connection->tableList());
    }
}
