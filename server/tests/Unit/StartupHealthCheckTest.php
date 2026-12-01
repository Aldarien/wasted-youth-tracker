<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\Health\StartupHealthCheck;
use Zieren\WYT\Infrastructure\Persistence\Connection;

final class StartupHealthCheckTest extends TestCase
{
    private string $base;
    /** @var array<string, array{env: mixed, getenv: string|false}> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wyt-health-' . bin2hex(random_bytes(6));
        foreach (['DB_NAME' => 'x', 'DB_USER' => 'x', 'DB_HOST' => 'x'] as $name => $value) {
            $this->saved[$name] = ['env' => $_ENV[$name] ?? null, 'getenv' => getenv($name)];
            putenv("$name=$value");
            $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $previous) {
            $previous['getenv'] === false ? putenv($name) : putenv($name . '=' . $previous['getenv']);
            if ($previous['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $previous['env'];
            }
        }
        foreach (glob($this->base . '/*') ?: [] as $entry) {
            @rmdir($entry);
        }
        @rmdir($this->base);
    }

    public function testMissingDirectoryIsCreated(): void
    {
        $this->assertNull(StartupHealthCheck::directoryProblem($this->base . '/logs'));
        $this->assertDirectoryExists($this->base . '/logs');
    }

    public function testDirectoryUnderAFileIsReportedAsUncreatable(): void
    {
        mkdir($this->base);
        $file = $this->base . '/file';
        touch($file);

        $problem = StartupHealthCheck::directoryProblem($file . '/sub');
        $this->assertNotNull($problem);
        $this->assertStringContainsString('cannot be created', $problem);
        unlink($file);
    }

    public function testNonWritableDirectoryNamesTheSettingAndThePath(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }
        mkdir($this->base);
        $dir = $this->base . '/ro';
        mkdir($dir, 0500);

        $connection = $this->createMock(Connection::class);
        $check = new StartupHealthCheck(new EnvironmentConfig(), $connection, ['LOG_DIRECTORY' => $dir]);
        try {
            $check->validate();
            $this->fail('Expected a RuntimeException');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('LOG_DIRECTORY (' . $dir . ') is not writable', $exception->getMessage());
            $this->assertStringContainsString('writable volume or tmpfs', $exception->getMessage());
        }
        chmod($dir, 0700);
    }

    public function testWritableDirectoriesPassAndTheDatabaseIsProbed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('query')->with('SELECT 1')->willReturn([]);
        $check = new StartupHealthCheck(new EnvironmentConfig(), $connection, ['TWIG_CACHE_DIR' => $this->base . '/twig']);
        $check->validate();
        $this->assertDirectoryExists($this->base . '/twig');
    }
}
