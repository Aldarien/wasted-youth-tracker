<?php

namespace Zieren\WYT\Tests\Integration;

use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Command\AddDeviceCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Tests\Support\TestDevice;

/** A parent approves an update; only then is it offered to and downloadable by that PC. */
final class ClientUpdateTest extends WebTestCase
{
    private const MSI = "MSI\x00the-new-client";

    private string $dir;
    private App $app;
    private TestDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/wyt-up-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . '/wasted-youth-tracker-0.2.0.msi', self::MSI);
        $_ENV['CLIENT_MSI_DIR'] = $this->dir;
        putenv('CLIENT_MSI_DIR=' . $this->dir);
        $this->app = $this->buildApp('proxy');
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->device = $this->enroll();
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

    private function enroll(): TestDevice
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        $container->get(CommandBus::class)->dispatch(new AddDeviceCommand('PC', 'kevin'));
        $issued = $container->get(IssuedEnrollmentTokens::class)->take();
        $this->assertNotNull($issued);
        $device = new TestDevice();
        $response = $this->app->handle($device->enrollRequest($issued['token']));
        $device->deviceId = json_decode((string) $response->getBody(), true)['device_id'];
        return $device;
    }

    /** The next MSI version the server may offer is the one after the first self-updating client. */
    private function offerVersion(string $version): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        file_put_contents($this->dir . '/wasted-youth-tracker-' . $version . '.msi', self::MSI);
    }

    private function checkIn(string $version): ResponseInterface
    {
        $body = json_encode([
            'account' => ['sid' => 'S-1-5-21-1-2-3-1001', 'name' => 'kevin'],
            'last_error' => '',
            'windows' => [],
        ], JSON_THROW_ON_ERROR);
        return $this->app->handle(
            $this->device->request('POST', '/v1/rx', $body)->withHeader('X-WYT-Client-Version', $version)
        );
    }

    /** @return array<string, mixed> */
    private function config(string $version): array
    {
        $response = $this->app->handle(
            $this->device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-500')
                ->withHeader('X-WYT-Client-Version', $version)
        );
        $this->assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true);
    }

    private function download(string $version): ResponseInterface
    {
        return $this->app->handle(
            $this->device->request('GET', '/v1/client-package')->withHeader('X-WYT-Client-Version', $version)
        );
    }

    private function approve(): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/', [
            'approveUpdate' => '1',
            'deviceId' => (string) $this->device->deviceId,
        ]);
    }

    private function page(): string
    {
        return (string) $this->request($this->app, 'GET', '/')->getBody();
    }

    public function testNothingIsOfferedOrServedWithoutApproval(): void
    {
        $this->offerVersion('0.2.0');

        $rx = json_decode((string) $this->checkIn('0.1.16')->getBody(), true);

        $this->assertArrayNotHasKey('update', $rx);
        $this->assertSame(404, $this->download('0.1.16')->getStatusCode());
        $this->assertStringContainsString('name="approveUpdate" value="Update to 0.2.0"', $this->page());
    }

    public function testAnApprovedUpdateIsOfferedAndServedUntilThePcRunsIt(): void
    {
        $this->offerVersion('0.2.0');
        $this->checkIn('0.1.16');

        $this->assertSame(303, $this->approve()->getStatusCode());

        $rx = json_decode((string) $this->checkIn('0.1.16')->getBody(), true);
        $this->assertSame(
            ['version' => '0.2.0', 'size' => strlen(self::MSI), 'sha256' => hash('sha256', self::MSI)],
            $rx['update']
        );
        $file = $this->download('0.1.16');
        $this->assertSame(200, $file->getStatusCode());
        $this->assertSame(self::MSI, (string) $file->getBody());
        $this->assertStringContainsString('class="update-approved"', $this->page());

        // The new version reports: nothing more to do, and the button does not come back.
        $this->assertArrayNotHasKey('update', json_decode((string) $this->checkIn('0.2.0')->getBody(), true));
        $this->assertSame(404, $this->download('0.2.0')->getStatusCode());
        $this->assertStringNotContainsString('name="approveUpdate"', $this->page());
    }

    /** An account that is not tracked reports once, then only fetches its configuration. */
    public function testAnApprovedUpdateIsAlsoOfferedWithTheConfiguration(): void
    {
        $this->offerVersion('0.2.0');
        $this->checkIn('0.1.16');
        $before = $this->config('0.1.16');
        $this->assertArrayNotHasKey('update', $before);

        $this->approve();

        $config = $this->config('0.1.16');
        $this->assertSame(
            ['version' => '0.2.0', 'size' => strlen(self::MSI), 'sha256' => hash('sha256', self::MSI)],
            $config['update']
        );
        $this->assertSame($before['settings_version'], $config['settings_version']);
        $this->assertArrayNotHasKey('update', $this->config('0.2.0'));
    }

    public function testALaterInstallerNeedsANewApproval(): void
    {
        $this->offerVersion('0.2.0');
        $this->checkIn('0.1.16');
        $this->approve();

        $this->offerVersion('0.3.0');

        $this->assertArrayNotHasKey('update', json_decode((string) $this->checkIn('0.1.16')->getBody(), true));
        $this->assertSame(404, $this->download('0.1.16')->getStatusCode());
        $this->assertStringContainsString('value="Update to 0.3.0"', $this->page());
    }

    public function testAClientTooOldToUpdateItselfCannotBeApproved(): void
    {
        $this->offerVersion('0.2.0');
        $this->checkIn('0.1.15');

        $this->assertSame(400, $this->approve()->getStatusCode());
        $this->assertStringContainsString('class="update-manual"', $this->page());
        $this->assertStringNotContainsString('name="approveUpdate"', $this->page());
        $device = $this->app->getContainer()?->get(DeviceRepositoryInterface::class)->findById((int) $this->device->deviceId);
        $this->assertNull($device?->updateVersion);
    }

    public function testThePackageNeedsASignedRequest(): void
    {
        $response = $this->app->handle(new \Nyholm\Psr7\ServerRequest('GET', '/v1/client-package'));

        $this->assertSame(401, $response->getStatusCode());
    }
}
