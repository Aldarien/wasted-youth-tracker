<?php

namespace Zieren\WYT\Tests\Integration;

final class DeviceSchemaTest extends IntegrationTestCase
{
    public function testDevicesTableHasTheExpectedColumns(): void
    {
        $this->assertSame(
            ['id', 'name', 'public_key', 'default_user_id', 'created_at', 'enrolled_at', 'last_seen_at', 'revoked_at', 'client_version', 'update_version'],
            $this->columns('devices')
        );
    }

    public function testInitializeUpgradesADatabaseCreatedBeforeDevicesExisted(): void
    {
        $this->connection->rawQuery('DROP TABLE device_accounts');
        $this->connection->rawQuery('DROP TABLE uninstall_codes');
        $this->connection->rawQuery('DROP TABLE enrollment_tokens');
        $this->connection->rawQuery('DROP TABLE devices');
        $this->assertNotContains('devices', $this->connection->tableList());

        $this->initializer->initialize();
        $this->initializer->initialize(); // idempotent

        $this->assertContains('devices', $this->connection->tableList());
    }

    public function testPublicKeysAreUniqueAndCaseSensitive(): void
    {
        $row = ['name' => 'a', 'created_at' => 1];
        $this->connection->insert('devices', $row + ['public_key' => 'AbC']);
        $this->connection->insert('devices', $row + ['public_key' => 'abc']);
        $this->connection->insert('devices', $row + ['public_key' => null]);
        $this->connection->insert('devices', $row + ['public_key' => null]);

        $this->expectException(\PDOException::class);
        $this->connection->insert('devices', $row + ['public_key' => 'AbC']);
    }

    public function testEnrollmentTokensTableAndCascadeOnDeviceDelete(): void
    {
        $this->assertSame(
            ['token_hash', 'device_id', 'created_at', 'expires_at', 'used_at'],
            $this->columns('enrollment_tokens')
        );
        $this->connection->insert('devices', ['name' => 'a', 'created_at' => 1]);
        $id = $this->connection->insertId();
        $this->connection->insert('enrollment_tokens', [
            'token_hash' => str_repeat('a', 64), 'device_id' => $id, 'created_at' => 1, 'expires_at' => 2,
        ]);

        $this->connection->delete('devices', 'id = %i', $id);

        $this->assertNull($this->connection->queryFirstRow('SELECT 1 FROM enrollment_tokens'));
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $rows = $this->connection->query(
            'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
            $table
        );
        return array_map(static fn (array $r): string => (string) $r['c'], $rows);
    }
}
