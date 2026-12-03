<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use Slim\App;

/** GET /downloads/windows-client and the card on the devices tab. */
final class ClientDownloadTest extends WebTestCase
{
    private const NAME = 'wasted-youth-tracker-0.3.0.msi';
    private const CONTENT = "MSI\x00bytes-for-the-test";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/wyt-dl-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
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

    private function appWithDir(?string $dir, string $authMode = 'session'): App
    {
        $_ENV['CLIENT_MSI_DIR'] = $dir ?? '';
        putenv('CLIENT_MSI_DIR=' . ($dir ?? ''));
        return $this->buildApp($authMode);
    }

    private function signedInApp(?string $dir): App
    {
        $parent = $this->createParent();
        $app = $this->appWithDir($dir);
        $this->session->login((int) $parent->id);
        return $app;
    }

    public function testTheDevicesListShowsTheVersionAndFlagsOlderClients(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT); // version 0.3.0 on offer
        $app = $this->signedInApp($this->dir);
        $devices = $app->getContainer()?->get(\Zieren\WYT\Domain\Repository\DeviceRepositoryInterface::class);
        foreach (['Old PC' => '0.2.0', 'Current PC' => '0.3.0', 'Silent PC' => null] as $name => $version) {
            $device = $devices->add(new \Zieren\WYT\Domain\Entity\Device(null, $name, 'KEY-' . $name, null, 1, 2));
            $devices->touch((int) $device->id, 3, $version);
        }

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString('<th>Version</th>', $html);
        $this->assertMatchesRegularExpression('#Old PC</td>.*?0\.2\.0\s*<span class="outdated-flag"#s', $html);
        $this->assertSame(1, substr_count($html, 'class="outdated-flag"'), 'only the older client is flagged');
        $this->assertStringContainsString('>0.3.0</td>', $html);
    }

    public function testAnonymousVisitorIsSentToLoginAndGetsNoBytes(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->appWithDir($this->dir);

        $response = $this->request($app, 'GET', '/downloads/windows-client');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $this->assertStringNotContainsString('MSI', (string) $response->getBody());
    }

    public function testParentGetsTheNewestInstallerAsAnAttachment(): void
    {
        file_put_contents($this->dir . '/wasted-youth-tracker-0.2.0.msi', 'older');
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->signedInApp($this->dir);

        $response = $this->request($app, 'GET', '/downloads/windows-client');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="' . self::NAME . '"', $response->getHeaderLine('Content-Disposition'));
        $this->assertSame((string) strlen(self::CONTENT), $response->getHeaderLine('Content-Length'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(self::CONTENT, (string) $response->getBody());
    }

    public function testDownloadIsAudited(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->signedInApp($this->dir);

        $this->request($app, 'GET', '/downloads/windows-client');

        $rows = $this->connection->query("SELECT subject FROM audit_log WHERE action = 'DownloadWindowsClient'");
        $this->assertSame([self::NAME], array_column($rows, 'subject'));
    }

    public function testIs404WhenTheFeatureIsOff(): void
    {
        $this->assertSame(404, $this->request($this->signedInApp(null), 'GET', '/downloads/windows-client')->getStatusCode());
    }

    public function testIs404WhenTheDirectoryHasNoInstaller(): void
    {
        file_put_contents($this->dir . '/notes.txt', 'x');
        $app = $this->signedInApp($this->dir);

        $this->assertSame(404, $this->request($app, 'GET', '/downloads/windows-client')->getStatusCode());
    }

    public function testTraversalAttemptsReachNothing(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->signedInApp($this->dir);

        foreach ([
            '/downloads/windows-client/../../../etc/passwd',
            '/downloads/windows-client/' . self::NAME,
            '/downloads/windows-client?file=../../etc/passwd',
            '/downloads/windows-client?name=' . self::NAME,
        ] as $path) {
            if (str_contains($path, '?')) {
                // The query string is ignored: the answer is still the listed installer.
                $body = (string) $this->request($app, 'GET', $path)->getBody();
                $this->assertSame(self::CONTENT, $body, $path);
                continue;
            }
            // No route takes a file name, so extra path segments never match (Slim throws 404).
            try {
                $this->request($app, 'GET', $path);
                $this->fail('expected no route for ' . $path);
            } catch (\Slim\Exception\HttpNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDevicesTabShowsTheCardWithHashAndUnsignedNote(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->signedInApp($this->dir);

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString('href="/downloads/windows-client"', $html);
        $this->assertStringContainsString(self::NAME, $html);
        $this->assertStringContainsString('version 0.3.0', $html);
        $this->assertStringContainsString(hash('sha256', self::CONTENT), $html);
        $this->assertStringContainsString('unsigned', $html);
        $this->assertStringContainsString('unknown-publisher', $html);
    }

    public function testTheCardOffersTheSetupLauncherAndSaysToDoubleClickIt(): void
    {
        file_put_contents($this->dir . '/wasted-youth-tracker-0.3.0.msi', 'msi');
        file_put_contents($this->dir . '/wasted-youth-tracker-0.3.0-setup.exe', 'launcher');
        $app = $this->signedInApp($this->dir);

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString('Download wasted-youth-tracker-0.3.0-setup.exe', $html);
        $this->assertStringContainsString('double-click it', $html);
        $this->assertStringNotContainsString('msiexec /i', $html);
    }

    public function testDevicesTabHasNoCardWithoutAnInstaller(): void
    {
        $off = (string) $this->request($this->signedInApp(null), 'GET', '/')->getBody();
        $this->assertStringNotContainsString('/downloads/windows-client', $off);
    }

    public function testDeviceEndpointsCannotDownload(): void
    {
        file_put_contents($this->dir . '/' . self::NAME, self::CONTENT);
        $app = $this->signedInApp($this->dir);
        $this->session->logout();

        // A signed device request to the parent route is just an anonymous request.
        $response = $app->handle(new ServerRequest('GET', '/downloads/windows-client'));
        $this->assertSame(303, $response->getStatusCode());
    }
}
