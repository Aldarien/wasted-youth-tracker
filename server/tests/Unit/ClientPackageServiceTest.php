<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\ClientPackageService;

final class ClientPackageServiceTest extends TestCase
{
    private string $root;
    private string $dir;
    private string $outside;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/wyt-msi-test-' . bin2hex(random_bytes(4));
        $this->dir = $this->root . '/client';
        $this->outside = $this->root . '/outside';
        mkdir($this->dir, 0777, true);
        mkdir($this->outside, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->outside, $this->root] as $directory) {
            foreach (glob($directory . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
                if (is_link($entry) || is_file($entry)) {
                    unlink($entry);
                } elseif (is_dir($entry) && !in_array(basename($entry), ['.', '..', 'client', 'outside'], true)) {
                    rmdir($entry);
                }
            }
        }
        @rmdir($this->dir);
        @rmdir($this->outside);
        @rmdir($this->root);
    }

    private function service(?string $directory = null): ClientPackageService
    {
        return new ClientPackageService($directory ?? $this->dir, $this->root . '/hash-cache.json');
    }

    private function msi(string $name, string $content = 'msi-bytes', ?int $mtime = null): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);
        if ($mtime !== null) {
            touch($path, $mtime);
        }
        return $path;
    }

    public function testIsOffWhenTheDirectoryIsNotConfigured(): void
    {
        $service = $this->service('');

        $this->assertFalse($service->isEnabled());
        $this->assertNull($service->latest());
    }

    public function testEmptyOrMissingDirectoryHasNoPackage(): void
    {
        $this->assertNull($this->service()->latest());
        $this->assertNull($this->service($this->root . '/nope')->latest());
    }

    public function testPicksTheHighestVersionNotTheNewestFile(): void
    {
        $this->msi('wasted-youth-tracker-0.9.0.msi', 'a', 3000);
        $this->msi('wasted-youth-tracker-0.10.0.msi', 'bb', 1000); // numerically higher, older file
        $this->msi('wasted-youth-tracker-0.2.1.msi', 'ccc', 5000);

        $package = $this->service()->latest();

        $this->assertNotNull($package);
        $this->assertSame('wasted-youth-tracker-0.10.0.msi', $package->fileName);
        $this->assertSame('0.10.0', $package->version);
        $this->assertSame(2, $package->size);
        $this->assertSame(hash('sha256', 'bb'), $package->sha256);
        $this->assertSame(1000, $package->modifiedAt);
    }

    public function testFallsBackToModifiedTimeWithoutVersionsAndPrefersVersionedNames(): void
    {
        $this->msi('old.msi', 'x', 1000);
        $this->msi('new.msi', 'y', 2000);
        $this->assertSame('new.msi', $this->service()->latest()?->fileName);
        $this->assertNull($this->service()->latest()?->version);

        $this->msi('wasted-youth-tracker-0.0.1.msi', 'z', 10);
        $this->assertSame('wasted-youth-tracker-0.0.1.msi', $this->service()->latest()?->fileName);
    }

    public function testIgnoresJunkAndNonMsiAndDirectories(): void
    {
        file_put_contents($this->dir . '/readme.txt', 'x');
        file_put_contents($this->dir . '/wasted-youth-tracker-9.9.9.msi.part', 'x');
        file_put_contents($this->dir . '/wasted youth 9.9.9.msi', 'x'); // space: not a plain name
        file_put_contents($this->dir . '/empty.msi', '');
        mkdir($this->dir . '/folder-9.9.9.msi');
        $this->msi('wasted-youth-tracker-0.1.0.msi');

        $this->assertSame('wasted-youth-tracker-0.1.0.msi', $this->service()->latest()?->fileName);

        rmdir($this->dir . '/folder-9.9.9.msi');
    }

    public function testTheSetupLauncherWinsAtTheSameVersionAndOtherExesAreNeverOffered(): void
    {
        $this->msi('wasted-youth-tracker-0.2.0.msi');
        $this->msi('wasted-youth-tracker-0.2.0-setup.exe');
        $this->msi('evil.exe');
        $this->msi('wasted-youth-tracker-9.9.9.exe'); // not a -setup.exe name

        $latest = $this->service()->latest();
        $this->assertSame('wasted-youth-tracker-0.2.0-setup.exe', $latest?->fileName);
        $this->assertSame('setup', $latest?->kind);
        $this->assertSame('0.2.0', $latest?->version);
        $this->assertSame('wasted-youth-tracker-0.2.0.msi', $this->service()->latest(ClientPackageService::KIND_MSI)?->fileName);
        $this->assertSame('wasted-youth-tracker-0.2.0-setup.exe', $this->service()->latest(ClientPackageService::KIND_SETUP)?->fileName);
    }

    public function testANewerMsiBeatsAnOlderLauncher(): void
    {
        $this->msi('wasted-youth-tracker-0.2.0-setup.exe');
        $this->msi('wasted-youth-tracker-0.3.0.msi');

        $this->assertSame('wasted-youth-tracker-0.3.0.msi', $this->service()->latest()?->fileName);
    }

    public function testIgnoresASymlinkThatEscapesTheDirectory(): void
    {
        file_put_contents($this->outside . '/secret-9.9.9.msi', 'secret');
        if (!@symlink($this->outside . '/secret-9.9.9.msi', $this->dir . '/wasted-youth-tracker-9.9.9.msi')) {
            $this->markTestSkipped('symlinks are not available here');
        }

        $this->assertNull($this->service()->latest());

        $this->msi('wasted-youth-tracker-0.1.0.msi');
        $this->assertSame('wasted-youth-tracker-0.1.0.msi', $this->service()->latest()?->fileName);
    }

    public function testFollowsASymlinkThatStaysInsideTheDirectory(): void
    {
        $this->msi('wasted-youth-tracker-1.0.0.msi', 'real');
        if (!@symlink($this->dir . '/wasted-youth-tracker-1.0.0.msi', $this->dir . '/wasted-youth-tracker-1.0.1.msi')) {
            $this->markTestSkipped('symlinks are not available here');
        }

        // The listing name wins (it is what the parent sees); the bytes come from the real file.
        $package = $this->service()->latest();
        $this->assertSame('wasted-youth-tracker-1.0.1.msi', $package?->fileName);
        $this->assertSame(hash('sha256', 'real'), $package?->sha256);
    }

    public function testOpenRefusesAPackageOutsideTheDirectory(): void
    {
        $path = $this->msi('wasted-youth-tracker-0.1.0.msi');
        $package = $this->service()->latest();
        $this->assertNotNull($package);
        $handle = $this->service()->open($package);
        $this->assertIsResource($handle);
        fclose($handle);

        file_put_contents($this->outside . '/x.msi', 'x');
        $forged = new \Zieren\WYT\Application\Service\ClientPackage('x.msi', $this->outside . '/x.msi', null, 1, 1, 'h');
        $this->assertNull($this->service()->open($forged));

        unlink($path);
        $this->assertNull($this->service()->open($package), 'a file that vanished is not served');
    }

    public function testHashIsCachedByPathMtimeAndSize(): void
    {
        $path = $this->msi('wasted-youth-tracker-0.1.0.msi', 'AAAA', 1000);
        $first = $this->service()->latest();
        $this->assertSame(hash('sha256', 'AAAA'), $first?->sha256);

        // Same size and mtime but different bytes: only a cache hit can return the old hash.
        file_put_contents($path, 'BBBB');
        touch($path, 1000);
        $this->assertSame(hash('sha256', 'AAAA'), $this->service()->latest()?->sha256);

        // A changed mtime invalidates the entry.
        touch($path, 2000);
        $this->assertSame(hash('sha256', 'BBBB'), $this->service()->latest()?->sha256);

        // So does a changed size.
        file_put_contents($path, 'CCCCC');
        touch($path, 2000);
        $this->assertSame(hash('sha256', 'CCCCC'), $this->service()->latest()?->sha256);
    }

    public function testAnUnwritableCacheOnlyCostsARehash(): void
    {
        $this->msi('wasted-youth-tracker-0.1.0.msi', 'data');
        $service = new ClientPackageService($this->dir, '/proc/nonexistent/cache.json');

        $this->assertSame(hash('sha256', 'data'), $service->latest()?->sha256);
    }
}
