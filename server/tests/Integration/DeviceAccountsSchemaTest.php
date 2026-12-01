<?php

namespace Zieren\WYT\Tests\Integration;

final class DeviceAccountsSchemaTest extends IntegrationTestCase
{
    private function device(): int
    {
        $this->connection->insert('devices', ['name' => 'pc', 'created_at' => 1]);
        return $this->connection->insertId();
    }

    /** @return array<string, mixed> */
    private function account(int $deviceId, string $sid, array $extra = []): array
    {
        return $extra + [
            'device_id' => $deviceId, 'windows_sid' => $sid, 'windows_name' => 'kevin',
            'first_seen_at' => 1, 'last_seen_at' => 1,
        ];
    }

    public function testTableHasTheExpectedColumns(): void
    {
        $rows = $this->connection->query(
            'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = \'device_accounts\' ORDER BY ORDINAL_POSITION'
        );
        $this->assertSame(
            ['id', 'device_id', 'windows_sid', 'windows_name', 'user_id', 'mode', 'first_seen_at', 'last_seen_at'],
            array_column($rows, 'c')
        );
    }

    public function testInitializeCreatesTheTableOnADatabaseThatLacksIt(): void
    {
        $this->connection->rawQuery('DROP TABLE device_accounts');
        $this->assertNotContains('device_accounts', $this->connection->tableList());

        $this->initializer->initialize();
        $this->initializer->initialize(); // idempotent

        $this->assertContains('device_accounts', $this->connection->tableList());
    }

    public function testNewRowsDefaultToUnassigned(): void
    {
        $id = $this->device();
        $this->connection->insert('device_accounts', $this->account($id, 'S-1-5-21-1'));

        $row = $this->connection->queryFirstRow('SELECT mode, user_id FROM device_accounts');
        $this->assertSame('unassigned', $row['mode']);
        $this->assertNull($row['user_id']);
    }

    public function testDeviceAndSidAreUniqueAndSidIsCaseSensitive(): void
    {
        $id = $this->device();
        $other = $this->device();
        $this->connection->insert('device_accounts', $this->account($id, 'S-1-5-21-1'));
        $this->connection->insert('device_accounts', $this->account($other, 'S-1-5-21-1'));
        $this->connection->insert('device_accounts', $this->account($id, 's-1-5-21-1'));

        $this->expectException(\PDOException::class);
        $this->connection->insert('device_accounts', $this->account($id, 'S-1-5-21-1'));
    }

    public function testRowsFollowTheDeviceAndSurviveARemovedChild(): void
    {
        $id = $this->device();
        $this->connection->insert('users', ['id' => 'kevin']);
        $this->connection->insert('device_accounts', $this->account($id, 'S-1', ['user_id' => 'kevin', 'mode' => 'tracked']));

        $this->connection->delete('users', 'id = %s', 'kevin');
        $row = $this->connection->queryFirstRow('SELECT user_id FROM device_accounts');
        $this->assertIsArray($row);
        $this->assertNull($row['user_id']);

        $this->connection->delete('devices', 'id = %i', $id);
        $this->assertNull($this->connection->queryFirstRow('SELECT 1 FROM device_accounts'));
    }
}
