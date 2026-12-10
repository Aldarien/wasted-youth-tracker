<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/** P1-6.5: parents map Windows accounts to children from the devices list. */
final class AccountMappingUiTest extends WebTestCase
{
    private App $app;
    private Device $device;
    private DeviceAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $this->app->getContainer();
        $container?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $container?->get(UserManagementServiceInterface::class)->addUser('lena');
        $this->device = $container?->get(DeviceRepositoryInterface::class)
            ->add(new Device(null, 'Family PC', 'KEY', null, 1, 2));
        $this->account = $this->accounts()->recordSighting((int) $this->device->id, 'S-1-5-21-1-2-3-1001', 'kevin', 1767225600);
    }

    private function accounts(): DeviceAccountRepositoryInterface
    {
        return $this->app->getContainer()?->get(DeviceAccountRepositoryInterface::class);
    }

    private function reload(): DeviceAccount
    {
        $account = $this->accounts()->findById((int) $this->account->id);
        $this->assertNotNull($account);
        return $account;
    }

    /** @return array<string, string> */
    private function form(string $button, string $userId = ''): array
    {
        return [$button => '1', 'accountId' => (string) $this->account->id, 'userId' => $userId];
    }

    public function testDevicesListShowsTheAccountsWithTheirActions(): void
    {
        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('Windows accounts on Family PC', $page);
        $this->assertStringContainsString('S-1-5-21-1-2-3-1001', $page);
        $this->assertStringContainsString('name="assignAccount"', $page);
        $this->assertStringContainsString('name="untrackAccount"', $page);
        $this->assertStringNotContainsString('name="unassignAccount"', $page);
    }

    public function testAccountListIsClosedAndEachAccountIsDecidedInItsOwnBox(): void
    {
        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $device = (int) $this->device->id;
        $account = (int) $this->account->id;
        $this->assertStringContainsString('<details class="device-accounts" id="accounts-' . $device . '">', $page);
        $this->assertStringContainsString('popovertarget="account-' . $account . '" aria-label="Edit" title="Edit">', $page);
        $this->assertMatchesRegularExpression(
            '~<div id="account-' . $account . '" popover class="sort-popover account-popover">'
            . '(?:(?!</div>).)*name="assignAccount"~s',
            $page
        );
        $this->assertMatchesRegularExpression('~<input type="submit" class="row-button" name="revokeDevice"~', $page);
    }

    public function testDashboardCardListsAccountsWaitingForADecisionWithOneClickAssign(): void
    {
        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('id="unassigned-accounts"', $page);
        $this->assertStringContainsString('Unassigned accounts', $page);
        $this->assertStringContainsString('<strong>kevin</strong> on Family PC', $page);
        $this->assertStringContainsString('name="userId" value="lena">This is lena', $page);
    }

    public function testCardDisappearsOnceEveryAccountIsDecided(): void
    {
        $this->request($this->app, 'POST', '/', $this->form('untrackAccount'));

        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringNotContainsString('id="unassigned-accounts"', $page);
    }

    public function testCardButtonPostMapsTheAccountInOneStep(): void
    {
        // What the "This is kevin" button submits: the child comes from the button's own value.
        $this->request($this->app, 'POST', '/', ['accountId' => (string) $this->account->id, 'assignAccount' => '1', 'userId' => 'kevin']);

        $this->assertSame('kevin', $this->reload()->userId);
        $this->assertStringNotContainsString(
            'id="unassigned-accounts"',
            (string) $this->request($this->app, 'GET', '/')->getBody()
        );
    }

    public function testAssignMapsTheAccountToTheChild(): void
    {
        $response = $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'lena'));

        $this->assertSame(303, $response->getStatusCode());
        $account = $this->reload();
        $this->assertTrue($account->isTracked());
        $this->assertSame('lena', $account->userId);
        $page = (string) $this->request($this->app, 'GET', '/')->getBody();
        $this->assertStringContainsString('name="unassignAccount"', $page);
    }

    public function testAssignRejectsAnUnknownChildAndAnUnknownAccount(): void
    {
        $unknownChild = $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'ghost'));
        $unknownAccount = $this->request(
            $this->app,
            'POST',
            '/',
            ['assignAccount' => '1', 'accountId' => '9999', 'userId' => 'kevin']
        );

        $this->assertSame(400, $unknownChild->getStatusCode());
        $this->assertSame(400, $unknownAccount->getStatusCode());
        $this->assertTrue($this->reload()->isUnassigned());
    }

    public function testUntrackAndUnassign(): void
    {
        $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'kevin'));

        $this->request($this->app, 'POST', '/', $this->form('untrackAccount'));
        $this->assertTrue($this->reload()->isUntracked());
        $this->assertNull($this->reload()->userId);

        $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'kevin'));
        $this->request($this->app, 'POST', '/', $this->form('unassignAccount'));
        $this->assertTrue($this->reload()->isUnassigned());
    }

    public function testUnmappingAnAccountDoesNotRevokeTheDevice(): void
    {
        $this->request($this->app, 'POST', '/', $this->form('untrackAccount'));

        $device = $this->app->getContainer()?->get(DeviceRepositoryInterface::class)->findById((int) $this->device->id);
        $this->assertFalse($device?->isRevoked());
    }

    public function testDecisionsRequireTheCsrfToken(): void
    {
        $response = $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'kevin'), false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertTrue($this->reload()->isUnassigned());
    }

    public function testDecisionsAreWrittenToTheAuditLog(): void
    {
        $this->request($this->app, 'POST', '/', $this->form('assignAccount', 'kevin'));
        $this->request($this->app, 'POST', '/', $this->form('untrackAccount'));
        $this->request($this->app, 'POST', '/', $this->form('unassignAccount'));

        $actions = array_column($this->connection->query('SELECT action FROM audit_log ORDER BY id'), 'action');
        $this->assertSame(
            ['AssignDeviceAccountCommand', 'MarkDeviceAccountUntrackedCommand', 'UnassignDeviceAccountCommand'],
            $actions
        );
    }
}
