<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Tests\Support\TestDevice;

/** Add device, devices list and revoke button in the parent UI. */
final class DeviceUiTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
    }

    private function devices(): DeviceRepositoryInterface
    {
        return $this->app->getContainer()?->get(DeviceRepositoryInterface::class);
    }

    private function addDevice(string $name = 'Kevin laptop', string $child = 'kevin'): string
    {
        $response = $this->request($this->app, 'POST', '/devices', ['deviceName' => $name, 'userId' => $child]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return (string) $response->getBody();
    }

    private function tokenFrom(string $html): string
    {
        $this->assertSame(1, preg_match('#<code id="enrollment-token"[^>]*>([^<]+)</code>#', $html, $m));
        return $m[1];
    }

    public function testAddDeviceShowsTheTokenOnceAndItEnrolls(): void
    {
        $html = $this->addDevice();
        $token = $this->tokenFrom($html);

        $this->assertStringContainsString('shown only once', $html);
        $device = new TestDevice();
        $enrolled = $this->app->handle($device->enrollRequest($token));
        $this->assertSame(201, $enrolled->getStatusCode(), (string) $enrolled->getBody());

        $page = (string) $this->request($this->app, 'GET', '/')->getBody();
        $this->assertStringNotContainsString($token, $page, 'the token is never shown again');
        $this->assertStringNotContainsString($device->publicKey, $page, 'keys are not listed');
    }

    public function testAddDeviceShowsTheServerAddressAndTheSilentInstallCommand(): void
    {
        $html = $this->addDevice();
        $token = $this->tokenFrom($html);

        $this->assertSame(1, preg_match('#<code id="install-server"[^>]*>([^<]+)</code>#', $html, $server));
        $this->assertSame(1, preg_match('#<code id="install-command">([^<]+)</code>#', $html, $command));
        $this->assertStringContainsString('SERVER=' . $server[1] . ' ENROLL_TOKEN=' . $token, $command[1]);
    }

    public function testAddDeviceOffersCopyButtonsForTheTokenTheServerAndTheCommand(): void
    {
        $html = $this->addDevice();

        foreach (['enrollment-token', 'install-server', 'install-command'] as $id) {
            $this->assertStringContainsString('data-copy-target="' . $id . '"', $html);
            $this->assertStringContainsString('id="' . $id . '"', $html, 'the button points at an element that exists');
        }
        $this->assertStringContainsString('<script src="/assets/js/copy.js"></script>', $html);
    }

    public function testInstallCommandNamesTheMsiAndPrintsTheExitCode(): void
    {
        $html = $this->addDevice();

        $this->assertSame(1, preg_match('#<code id="install-command">([^<]+)</code>#', $html, $command));
        $text = html_entity_decode($command[1]);
        $this->assertMatchesRegularExpression('#\$PWD\\\\wasted-youth-tracker-[^ `]+\.msi#', $text, 'the real file name with its version, from the current folder');
        $this->assertStringContainsString('/l*v', $text);
        $this->assertStringContainsString('$p.ExitCode', $text);
    }

    public function testAddDeviceResponseIsNotCacheable(): void
    {
        $response = $this->request($this->app, 'POST', '/devices', ['deviceName' => 'pc', 'userId' => '']);

        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testAddDeviceRequiresTheCsrfToken(): void
    {
        $response = $this->request($this->app, 'POST', '/devices', ['deviceName' => 'pc'], false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->devices()->all());
    }

    public function testAddDeviceRequiresAParentSession(): void
    {
        $this->session->logout();

        $response = $this->request($this->app, 'POST', '/devices', ['deviceName' => 'pc']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $this->assertSame([], $this->devices()->all());
    }

    public function testAddDeviceWithUnknownChildIs400(): void
    {
        $response = $this->request($this->app, 'POST', '/devices', ['deviceName' => 'pc', 'userId' => 'ghost']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->devices()->all());
    }

    public function testDevicesListShowsNameStatusAndLastSeen(): void
    {
        $this->addDevice('Kevin laptop');
        $this->addDevice('Spare PC', '');
        $this->connection->rawQuery("UPDATE devices SET last_seen_at = 1767225600 WHERE name = 'Kevin laptop'");

        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('Kevin laptop', $page);
        $this->assertStringContainsString('Spare PC', $page);
        $this->assertStringContainsString('pending', $page);
        $this->assertStringContainsString('2026-01-01', $page);
        $this->assertStringContainsString('never', $page);
        $this->assertStringContainsString('name="revokeDevice"', $page);
    }

    public function testRevokeButtonRevokesAndHidesItself(): void
    {
        $token = $this->tokenFrom($this->addDevice());
        $device = new TestDevice();
        $device->deviceId = (int) json_decode(
            (string) $this->app->handle($device->enrollRequest($token))->getBody(),
            true
        )['device_id'];

        $response = $this->request($this->app, 'POST', '/', ['revokeDevice' => '1', 'deviceId' => (string) $device->deviceId]);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertTrue($this->devices()->findById((int) $device->deviceId)?->isRevoked());
        $this->assertStringNotContainsString('name="revokeDevice"', (string) $this->request($this->app, 'GET', '/')->getBody());
        $signed = $this->app->handle($device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001'));
        $this->assertSame(401, $signed->getStatusCode());
    }

    public function testRevokeAnUnknownDeviceIs400(): void
    {
        $response = $this->request($this->app, 'POST', '/', ['revokeDevice' => '1', 'deviceId' => '999']);

        $this->assertSame(400, $response->getStatusCode());
    }
}
