<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\ConsoleBlocksPresenter;

/** The devices and audit blocks of the console from the answers of ParentApi::devices() and ::audit(): the keyed shapes the templates read. */
final class ConsoleBlocksPresenterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function account(int $id, string $device = 'Study PC'): array
    {
        return [
            'account_id' => $id, 'device_id' => 7, 'sid' => 'S-1-' . $id, 'name' => 'ana-pc', 'mode' => 'tracked',
            'child' => 'ana', 'first_seen_at' => 100, 'last_seen_at' => 200, 'device' => $device,
        ];
    }

    /** @return array<string, mixed> */
    private static function devices(array $override = []): array
    {
        return $override + [
            'devices' => [[
                'device_id' => 7, 'name' => 'Study PC', 'status' => 'active', 'child' => 'ana', 'created_at' => 10,
                'last_seen_at' => 300, 'client_version' => '0.2.0', 'outdated' => true, 'update' => 'available',
                'update_version' => '0.3.0', 'uninstalled' => false, 'accounts' => [self::account(3)],
            ]],
            'unassigned_accounts' => [self::account(4, 'Gone PC')],
            'client_package' => [
                'file_name' => 'wyt-0.3.0.msi', 'version' => '0.3.0', 'size' => 1572864, 'modified_at' => 400,
                'sha256' => 'abc', 'kind' => 'msi',
            ],
        ];
    }

    public function testADeviceKeepsTheKeysTheDevicesTemplateReads(): void
    {
        $blocks = (new ConsoleBlocksPresenter())->devices(self::devices());

        $this->assertSame([[
            'id' => 7, 'name' => 'Study PC', 'status' => 'active', 'childId' => 'ana', 'createdAt' => 10,
            'lastSeenAt' => 300, 'clientVersion' => '0.2.0', 'outdated' => true, 'update' => 'available',
            'updateVersion' => '0.3.0', 'uninstalled' => false,
            'accounts' => [[
                'id' => 3, 'deviceId' => 7, 'sid' => 'S-1-3', 'name' => 'ana-pc', 'mode' => 'tracked',
                'childId' => 'ana', 'firstSeenAt' => 100, 'lastSeenAt' => 200,
            ]],
        ]], $blocks['devices']);
    }

    public function testAnUnassignedAccountNamesItsDevice(): void
    {
        $blocks = (new ConsoleBlocksPresenter())->devices(self::devices());

        $this->assertSame(4, $blocks['unassignedAccounts'][0]['id']);
        $this->assertSame('Gone PC', $blocks['unassignedAccounts'][0]['deviceName']);
        $this->assertSame(100, $blocks['unassignedAccounts'][0]['firstSeenAt']);
    }

    public function testThePackageGetsItsSizeInMegabytesToOneDecimal(): void
    {
        $blocks = (new ConsoleBlocksPresenter())->devices(self::devices());

        $this->assertSame(
            ['fileName' => 'wyt-0.3.0.msi', 'version' => '0.3.0', 'size' => 1572864, 'sizeMb' => 1.5, 'modifiedAt' => 400, 'sha256' => 'abc', 'kind' => 'msi'],
            $blocks['clientPackage']
        );
    }

    public function testWithoutAnInstallerThereIsNoPackage(): void
    {
        $blocks = (new ConsoleBlocksPresenter())->devices(self::devices(['client_package' => null]));

        $this->assertNull($blocks['clientPackage']);
    }

    public function testAuditEntriesKeepTheKeysTheConsoleReads(): void
    {
        $entries = (new ConsoleBlocksPresenter())->audit(['entries' => [
            ['id' => 5, 'at' => 900, 'action' => 'AddUserCommand', 'subject' => 'kid', 'detail' => '{}', 'parent' => 'mum', 'token' => null],
            ['id' => 4, 'at' => 800, 'action' => 'Seed', 'subject' => '', 'detail' => '', 'parent' => null, 'token' => 'Phone'],
        ]]);

        $this->assertSame([
            ['createdAt' => 900, 'parentName' => 'mum', 'tokenName' => null, 'action' => 'AddUserCommand', 'subject' => 'kid', 'detail' => '{}'],
            ['createdAt' => 800, 'parentName' => null, 'tokenName' => 'Phone', 'action' => 'Seed', 'subject' => '', 'detail' => ''],
        ], $entries);
    }
}
