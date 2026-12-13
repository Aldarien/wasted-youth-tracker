<?php

namespace Zieren\WYT\Tests\Integration;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Entity\UninstallCode;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository;

/**
 * The devices block, the Windows client card, the unassigned-accounts card and the "Parent activity" block of GET /
 * as they are today, pinned before they move onto the parent API: what a reader sees, the form field names and ids,
 * escaping, empty states and the cap and order of the audit log. One device of every state, accounts of every mode.
 */
final class DevicesAndAuditPagesCharacterizationTest extends PageTestCase
{
    private const MSI = 'wasted-youth-tracker-0.3.0.msi';

    private string $dir;
    private string $content;
    private int $now;

    protected function setUp(): void
    {
        // The installer directory is read when the app is built, so it exists before the parent's setUp.
        $this->dir = sys_get_temp_dir() . '/wyt-dev-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->content = str_repeat('x', 1572864); // 1.5 MB
        file_put_contents($this->dir . '/' . self::MSI, $this->content);
        touch($this->dir . '/' . self::MSI, 1767355200); // 2026-01-02, around noon
        $_ENV['CLIENT_MSI_DIR'] = $this->dir;
        putenv('CLIENT_MSI_DIR=' . $this->dir);
        parent::setUp();
        $this->now = $this->freezeAtNoon()->getTimestamp();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
        unset($_ENV['CLIENT_MSI_DIR']);
        putenv('CLIENT_MSI_DIR');
        parent::tearDown();
    }

    public function testEveryStateOfDeviceHasItsRowStatusVersionLastSeenAndButtons(): void
    {
        $ids = $this->everyStateOfDevice();

        $block = $this->devicesBlock($this->page('/'));
        $rows = $this->deviceRows($block);

        // Newest first; revoked devices are not in this table.
        $this->assertSame(
            ['(unnamed)', 'New PC', 'Silent PC', 'Current PC', 'Ancient PC', 'Approved PC', 'Old PC'],
            array_map(static fn (DOMElement $row): string => self::cell($row, 1), $rows)
        );
        [$unnamed, $pending, $silent, $current, $ancient, $approved, $old] = $rows;

        $this->assertSame('active', self::cell($unnamed, 2));
        $this->assertSame('–', self::cell($unnamed, 3));
        $this->assertSame('never', self::cell($unnamed, 4));
        $this->assertStringContainsString('action="/devices/' . $ids['unnamed'] . '/uninstall-code"', self::html($unnamed));
        $this->assertStringContainsString('name="revokeDevice" value="Revoke"', self::html($unnamed));
        $this->assertStringContainsString('<input type="hidden" name="deviceId" value="' . $ids['unnamed'] . '">', self::html($unnamed));

        $this->assertSame(
            'pending Waiting for the PC: enter the token there. Cancel it if you do not need this device.',
            self::cell($pending, 2)
        );
        $this->assertSame('never', self::cell($pending, 4));
        $this->assertStringContainsString('name="revokeDevice" value="Cancel"', self::html($pending));
        $this->assertStringNotContainsString('uninstall-code', self::html($pending), 'a PC that has not enrolled has no code to remove it');

        $this->assertSame('–', self::cell($silent, 3), 'older clients never report their version');
        $this->assertStringContainsString('This PC has not reported its version yet; older clients never do.', self::html($silent));
        $this->assertSame('never', self::cell($silent, 4));

        $this->assertSame('0.3.0', self::cell($current, 3), 'up to date: no flag, no update');
        $this->assertSame(date('Y-m-d H:i', $this->now - 60), self::cell($current, 4));
        $this->assertStringNotContainsString('outdated-flag', self::html($current));
        $this->assertStringNotContainsString('approveUpdate', self::html($current));

        $this->assertSame('0.1.0 Outdated Install the new version on this PC by hand this once; later ones can be done from here.', self::cell($ancient, 3));
        $this->assertStringContainsString('<small class="update-manual">', self::html($ancient));
        $this->assertStringNotContainsString('approveUpdate', self::html($ancient));

        $this->assertSame('0.2.5 Outdated Update to 0.3.0 approved: the PC installs it the next time it reports.', self::cell($approved, 3));
        $this->assertStringContainsString('<small class="update-approved">', self::html($approved));
        $this->assertStringNotContainsString('name="approveUpdate"', self::html($approved));

        $this->assertSame('0.2.0 Outdated', self::cell($old, 3));
        $this->assertStringContainsString('<span class="outdated-flag" title="The installer on offer here is version 0.3.0.">Outdated</span>', self::html($old));
        $this->assertStringContainsString('<input type="hidden" name="deviceId" value="' . $ids['old'] . '">', self::html($old));
        $this->assertStringContainsString('<input type="submit" class="row-button" name="approveUpdate" value="Update to 0.3.0"', self::html($old));
        $this->assertStringContainsString('Revoke\u0020Old\u0020PC', self::html($old));
        $this->assertSame(date('Y-m-d H:i', $this->now - 120), self::cell($old, 4));
    }

    public function testRevokedAndUninstalledDevicesAreListedApartWithoutButtons(): void
    {
        $this->everyStateOfDevice();

        $block = $this->devicesBlock($this->page('/'));

        $this->assertStringContainsString('<summary>Removed or uninstalled devices (2)</summary>', $block);
        $removed = $this->between($block, '<details class="removed-devices">', '</details>');
        $rows = (new DOMXPath($this->dom($removed)))->query('//table/tr[td]');
        $this->assertNotFalse($rows);
        $listed = [];
        foreach ($rows as $row) {
            $listed[] = array_map(static fn (int $i): string => self::cell($row, $i), [1, 2, 3]);
        }
        $this->assertSame(
            [['Removed PC', 'uninstalled', 'never'], ['Gone PC', 'revoked', date('Y-m-d H:i', $this->now - 86400)]],
            $listed
        );
        $this->assertStringNotContainsString('revokeDevice', $removed);
        $this->assertStringNotContainsString('uninstall-code', $removed);
    }

    public function testWindowsAccountsOfADeviceAreListedWithTheirStateChildAndEditBox(): void
    {
        $ids = $this->everyStateOfDevice();

        $block = $this->devicesBlock($this->page('/'));

        $details = $this->between($block, '<details class="device-accounts" id="accounts-' . $ids['current'] . '">', '</details>');
        $this->assertStringContainsString('<summary>Windows accounts on Current PC (3)</summary>', $details);
        $rows = (new DOMXPath($this->dom($details)))->query('//table/tr[td]');
        $this->assertNotFalse($rows);
        $listed = [];
        foreach ($rows as $row) {
            $listed[] = array_map(static fn (int $i): string => self::cell($row, $i), [1, 2, 3, 4]);
        }
        $this->assertSame(
            [
                ['ana-pcS-1-5-21-2', 'Tracked', 'ana', date('Y-m-d H:i', $this->now - 9000)],
                ['mum-pcS-1-5-21-3', 'Parent / untracked', '-', date('Y-m-d H:i', $this->now - 8000)],
                ['(name not reported yet)S-1-5-21-4', 'Unassigned', '-', date('Y-m-d H:i', $this->now - 7200)],
            ],
            $listed,
            'oldest first; a blank name is "(name not reported yet)"'
        );
        $this->assertStringContainsString('<small title="Windows account id (SID)">S-1-5-21-2</small>', $details);

        $ana = $this->between($details, '<div id="account-' . $ids['anaAccount'] . '" popover', '</form>');
        $this->assertStringContainsString('<h4>Windows account: ana-pc</h4>', $ana);
        $this->assertStringContainsString('<input type="hidden" name="accountId" value="' . $ids['anaAccount'] . '">', $ana);
        $this->assertStringContainsString('aria-label="Child for ana-pc"', $ana);
        $this->assertStringContainsString('<option value="ana" selected>ana</option>', $ana);
        $this->assertStringContainsString('name="assignAccount" value="Change child"', $ana);
        $this->assertStringContainsString('name="untrackAccount" value="Parent / untracked"', $ana);
        $this->assertStringContainsString('name="unassignAccount" value="Unassign"', $ana);

        $mum = $this->between($details, '<div id="account-' . $ids['mumAccount'] . '" popover', '</form>');
        $this->assertStringContainsString('name="assignAccount" value="Assign to child"', $mum);
        $this->assertStringNotContainsString('name="untrackAccount"', $mum);
        $this->assertStringContainsString('name="unassignAccount" value="Unassign"', $mum);

        $blank = $this->between($details, '<div id="account-' . $ids['blankAccount'] . '" popover', '</form>');
        $this->assertStringContainsString('<h4>Windows account: (name not reported yet)</h4>', $blank);
        $this->assertStringContainsString('name="untrackAccount" value="Parent / untracked"', $blank);
        $this->assertStringNotContainsString('name="unassignAccount"', $blank);

        $this->assertStringContainsString('<summary>Windows accounts on (unnamed) (1)</summary>', $block);
        $this->assertStringContainsString('<summary>Windows accounts on Silent PC (0)</summary>', $block);
        $this->assertStringContainsString('<p class="empty-state">No Windows account has reported from this device yet.</p>', $block);
        $this->assertStringNotContainsString('id="accounts-' . $ids['pending'] . '"', $block, 'a pending device has no accounts box');
    }

    public function testTheWindowsClientCardOffersTheInstallerWithItsFacts(): void
    {
        $this->everyStateOfDevice();

        $block = $this->devicesBlock($this->page('/'));
        $card = $this->between($block, '<section class="client-download"', '</section>');

        $this->assertStringContainsString('<h4 id="client-download-title">Windows client</h4>', $card);
        $this->assertStringContainsString('<a class="touch-link" id="client-download-link" href="/downloads/windows-client" download>Download ' . self::MSI . '</a>', $card);
        $this->assertStringContainsString('(version 0.3.0, 1.5 MB, ' . date('Y-m-d', 1767355200) . ')', self::text($card));
        $this->assertStringContainsString('<code id="client-sha256" class="token-code">' . hash('sha256', $this->content) . '</code>', $card);
        $this->assertStringContainsString('msiexec /i', $card);
        $this->assertStringContainsString('<strong>unsigned</strong>', $card);
    }

    public function testTheAddDeviceFormOffersEveryChild(): void
    {
        $this->richConsole();

        $block = $this->devicesBlock($this->page('/'));
        $form = $this->between($block, '<form method="post" action="/devices" class="inline-form">', '</form>');

        $this->assertStringContainsString('<input type="hidden" name="_csrf" value="', $form);
        $this->assertStringContainsString('<input type="text" name="deviceName" maxlength="100" placeholder="Device name, e.g. Alex\'s laptop">', str_replace('&#039;', "'", $form));
        $this->assertStringContainsString('<select name="userId" aria-label="Child for the first Windows account of this device">', $form);
        $this->assertSame(
            ['', 'ana', 'ben'],
            $this->optionValues($form)
        );
        $this->assertStringContainsString('<input type="submit" value="Add device">', $form);
    }

    public function testWithNothingYetThePageSaysSoInEveryBlock(): void
    {
        $html = $this->page('/');
        $block = $this->devicesBlock($html);

        $this->assertStringContainsString('<p class="empty-state">No devices yet.</p>', $block);
        $this->assertStringNotContainsString('<table class="config-table">', $block);
        $this->assertStringNotContainsString('removed-devices', $block);
        $this->assertStringNotContainsString('id="unassigned-accounts"', $html);
        $this->assertStringContainsString('<p class="empty-state">No activity recorded yet.</p>', $html);
        $this->assertStringNotContainsString('audit-log', $html);
    }

    public function testTheCardOfUnassignedAccountsNamesTheDeviceAndTheTimeInOrder(): void
    {
        $ids = $this->everyStateOfDevice();

        $html = $this->page('/');
        $card = $this->between($html, '<section class="needs-attention unassigned-accounts" id="unassigned-accounts">', '</section>');

        $this->assertStringContainsString('only get a short daily allowance (30 min) and nothing is recorded.', self::text($card));
        $items = $this->items($card);
        $this->assertSame(
            [
                '(name not reported yet) on Current PC (first seen ' . date('Y-m-d H:i', $this->now - 7200) . ') ',
                'visitor on Gone PC (first seen ' . date('Y-m-d H:i', $this->now - 3600) . ') ',
                'newbie on (unnamed) (first seen ' . date('Y-m-d H:i', $this->now - 1800) . ') ',
            ],
            array_map(static fn (string $item): string => preg_replace('~\s*This is .*$~', ' ', $item) ?? $item, $items)
        );
        $this->assertStringContainsString('<small title="S-1-5-21-4">', $card);
        $this->assertStringContainsString('<small title="S-1-5-21-5">', $card);
        $this->assertStringContainsString('<input type="hidden" name="accountId" value="' . $ids['blankAccount'] . '">', $card);
        $this->assertStringContainsString('<input type="hidden" name="accountId" value="' . $ids['visitorAccount'] . '">', $card);
        $this->assertSame(3, substr_count($card, '<input type="hidden" name="assignAccount" value="1">'));
        $this->assertSame(3, substr_count($card, '<button type="submit" name="userId" value="ana">This is ana</button>'));
        $this->assertSame(3, substr_count($card, 'name="untrackAccount" value="Parent / untracked"'));
        $this->assertStringContainsString('<strong>(name not reported yet)</strong>', $card);
    }

    public function testParentActivityListsTheLatestChangesNewestFirstEscapedWithTheirDetailAsTooltip(): void
    {
        $mum = $this->parentId;
        $dad = (int) $this->createParent('dad')->id;
        $token = (new PdoParentTokenRepository($this->connection))->add(
            new ParentToken(null, $dad, '<laptop>', TokenLevel::Daily, str_repeat('a', 64), 1, 9000)
        );
        $this->audit($mum, 'AddUserCommand', 'kid', 'a "quoted" <b>detail</b>', $this->now - 7200);
        $this->audit(null, 'SetClassCommand', '<i>games</i>', '', $this->now - 3600);
        $this->audit($dad, 'GrantMinutesCommand', 'kid', 'minutes 15', $this->now - 60, $token->id);

        $html = $this->page('/');

        $this->assertStringContainsString('<p class="help-text">The latest 50 changes made here or with an access token. Read-only.</p>', $html);
        $table = $this->between($html, '<table class="config-table audit-log">', '</table>');
        $this->assertStringContainsString('<thead><tr><th>When</th><th>Parent</th><th>Action</th><th>Subject</th></tr></thead>', $table);
        $rows = (new DOMXPath($this->dom($table)))->query('//tbody/tr');
        $this->assertNotFalse($rows);
        $listed = [];
        foreach ($rows as $row) {
            $listed[] = array_map(static fn (int $i): string => self::cell($row, $i), [1, 2, 3, 4]);
        }
        $this->assertSame(
            [
                [date('Y-m-d H:i', $this->now - 60), 'dad (via <laptop>)', 'GrantMinutesCommand', 'kid'],
                [date('Y-m-d H:i', $this->now - 3600), '-', 'SetClassCommand', '<i>games</i>'],
                [date('Y-m-d H:i', $this->now - 7200), 'mum', 'AddUserCommand', 'kid'],
            ],
            $listed,
            'without a parent (proxy mode) the parent shows as a dash'
        );
        $this->assertStringContainsString('<tr title="a &quot;quoted&quot; &lt;b&gt;detail&lt;/b&gt;">', $table);
        $this->assertStringContainsString('<td>dad (via &lt;laptop&gt;)</td>', $table);
        $this->assertStringContainsString('<td>&lt;i&gt;games&lt;/i&gt;</td>', $table);
        $this->assertStringNotContainsString('<b>detail</b>', $html);
    }

    public function testParentActivityKeepsTheNewestFiftyAndOffersTenTwentyFiveOrFifty(): void
    {
        for ($i = 1; $i <= 52; $i++) {
            $this->audit($this->parentId, 'Seed' . $i, '', '', $i);
        }

        $html = $this->page('/');

        $table = $this->between($html, '<table class="config-table audit-log">', '</table>');
        preg_match_all('~<td>(Seed\d+)</td>~', $table, $actions);
        $this->assertCount(50, $actions[1]);
        $this->assertSame('Seed52', $actions[1][0]);
        $this->assertSame('Seed3', $actions[1][49]);
        $this->assertStringContainsString('<select id="audit-rows" class="row-limit" data-items="#audit-scroll tbody tr">', $html);
        $this->assertStringContainsString('<option value="10" selected>10</option><option value="25">25</option><option value="50">50</option>', $html);
        $this->assertStringContainsString('<div class="scroll-box" id="audit-scroll">', $html);
    }

    /**
     * One device of every state, newest last: active with an old, an approved, an unreachable and a current
     * client, one that never reported a version, a pending one, an unnamed one, a revoked one and an uninstalled
     * one. Accounts: ana's, a parent's and one nobody described on Current PC, two waiting for a decision elsewhere.
     *
     * @return array<string, int>
     */
    private function everyStateOfDevice(): array
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $devices = $this->service(DeviceRepositoryInterface::class);
        $at = $this->now;
        $ids = [];
        $ids['old'] = (int) $devices->add(new Device(null, 'Old PC', 'KEY-a', 'ana', 1, 2, $at - 120, null, '0.2.0'))->id;
        $ids['approved'] = (int) $devices->add(new Device(null, 'Approved PC', 'KEY-b', null, 1, 2, $at - 180, null, '0.2.5', '0.3.0'))->id;
        $ids['ancient'] = (int) $devices->add(new Device(null, 'Ancient PC', 'KEY-c', null, 1, 2, $at - 240, null, '0.1.0'))->id;
        $ids['current'] = (int) $devices->add(new Device(null, 'Current PC', 'KEY-d', null, 1, 2, $at - 60, null, '0.3.0'))->id;
        $ids['silent'] = (int) $devices->add(new Device(null, 'Silent PC', 'KEY-e', null, 1, 2))->id;
        $ids['pending'] = (int) $devices->add(new Device(null, 'New PC', null, 'ana', 1))->id;
        $ids['unnamed'] = (int) $devices->add(new Device(null, '', 'KEY-g', null, 1, 2))->id;
        $ids['gone'] = (int) $devices->add(new Device(null, 'Gone PC', 'KEY-h', null, 1, 2, $at - 86400, $at - 3600))->id;
        $ids['removed'] = (int) $devices->add(new Device(null, 'Removed PC', 'KEY-i', null, 1, 2, null, $at - 3600))->id;
        $this->service(UninstallCodeRepositoryInterface::class)->save(new UninstallCode($ids['removed'], 'hash', 100, 200, 0, 150));

        $accounts = $this->service(DeviceAccountRepositoryInterface::class);
        $ids['anaAccount'] = (int) $accounts->recordSighting($ids['current'], 'S-1-5-21-2', 'ana-pc', $at - 9000)->id;
        $accounts->assign($ids['anaAccount'], 'ana');
        $ids['mumAccount'] = (int) $accounts->recordSighting($ids['current'], 'S-1-5-21-3', 'mum-pc', $at - 8000)->id;
        $accounts->markUntracked($ids['mumAccount']);
        $ids['blankAccount'] = (int) $accounts->recordSighting($ids['current'], 'S-1-5-21-4', '', $at - 7200)->id;
        $ids['visitorAccount'] = (int) $accounts->recordSighting($ids['gone'], 'S-1-5-21-5', 'visitor', $at - 3600)->id;
        $accounts->recordSighting($ids['unnamed'], 'S-1-5-21-6', 'newbie', $at - 1800);
        return $ids;
    }

    private function audit(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void
    {
        $this->connection->insert('audit_log', [
            'parent_id' => $parentId, 'token_id' => $tokenId, 'action' => $action,
            'subject' => $subject, 'detail' => $detail, 'created_at' => $at,
        ]);
    }

    private function devicesBlock(string $html): string
    {
        return $this->between($html, '<h3>Devices</h3>', '<div class="workspace-panel" id="rules" hidden>');
    }

    /** @return list<DOMElement> the rows of the devices table (not the rows of accounts under them) */
    private function deviceRows(string $block): array
    {
        $rows = (new DOMXPath($this->dom($block)))->query("(//table[contains(@class, 'config-table')])[1]/tr[td and not(contains(@class, 'device-accounts-row'))]");
        $this->assertNotFalse($rows);
        return array_values(iterator_to_array($rows));
    }

    private function dom(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        return $dom;
    }

    /** The text of the nth (1-based) cell of a row, white space collapsed. */
    private static function cell(DOMNode $row, int $n): string
    {
        $cells = (new DOMXPath($row->ownerDocument))->query('./td', $row);
        return trim((string) preg_replace('/\s+/u', ' ', $cells->item($n - 1)?->textContent ?? ''));
    }

    private static function html(DOMNode $node): string
    {
        return (string) $node->ownerDocument->saveHTML($node);
    }

    /** @return list<string> the value of every option */
    private function optionValues(string $html): array
    {
        preg_match_all('~<option value="([^"]*)"~', $html, $matches);
        return $matches[1];
    }

    /** @return list<string> the text of each list item */
    private function items(string $html): array
    {
        preg_match_all('~<li\b.*?</li>~s', $html, $matches);
        return array_map(static fn (string $item): string => self::text($item) . ' ', $matches[0]);
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($html, $to, $start + strlen($from));
        $this->assertNotFalse($end, $to);
        return substr($html, $start, $end - $start);
    }
}
