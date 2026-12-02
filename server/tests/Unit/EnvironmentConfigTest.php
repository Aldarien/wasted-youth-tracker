<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;

final class EnvironmentConfigTest extends TestCase
{
    private const NAME = 'WYT_TEST_SECRET';

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testPlainVariableIsUsed(): void
    {
        $this->set(self::NAME, 'plain');
        $this->assertSame('plain', (new EnvironmentConfig())->getString(self::NAME));
    }

    public function testFileVariantIsReadAndTrailingNewlineRemoved(): void
    {
        $this->set(self::NAME . '_FILE', $this->secretFile("s3cret value\n"));
        $config = new EnvironmentConfig();
        $this->assertSame('s3cret value', $config->getString(self::NAME));
        $this->assertSame('s3cret value', $config->getStringOrFail(self::NAME));
        $this->assertTrue($config->has(self::NAME));
    }

    public function testOnlyLineBreaksAreTrimmed(): void
    {
        $this->set(self::NAME . '_FILE', $this->secretFile(" pa ss \r\n"));
        $this->assertSame(' pa ss ', (new EnvironmentConfig())->getString(self::NAME));
    }

    public function testFileVariantWorksForTypedGetters(): void
    {
        $this->set(self::NAME . '_FILE', $this->secretFile("42\n"));
        $this->assertSame(42, (new EnvironmentConfig())->getInt(self::NAME));
    }

    public function testBothPlainAndFileIsRejected(): void
    {
        $this->set(self::NAME, 'a');
        $this->set(self::NAME . '_FILE', $this->secretFile('b'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only one of ' . self::NAME);
        (new EnvironmentConfig())->getString(self::NAME);
    }

    public function testEmptyFileVariableIsIgnored(): void
    {
        $this->set(self::NAME, 'plain');
        $this->set(self::NAME . '_FILE', '');
        $this->assertSame('plain', (new EnvironmentConfig())->getString(self::NAME));
    }

    public function testMissingFileFailsWithTheVariableAndPath(): void
    {
        $this->set(self::NAME . '_FILE', '/nonexistent/wyt-secret');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::NAME . '_FILE points to /nonexistent/wyt-secret');
        (new EnvironmentConfig())->getString(self::NAME);
    }

    public function testUnsetFallsBackToDefault(): void
    {
        $config = new EnvironmentConfig();
        $this->assertNull($config->getString(self::NAME));
        $this->assertSame('d', $config->getString(self::NAME, 'd'));
        $this->assertFalse($config->has(self::NAME));
    }

    private function secretFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wyt-secret-');
        file_put_contents($path, $contents);
        $this->files[] = $path;
        return $path;
    }

    private function set(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }

    private function clear(): void
    {
        foreach ([self::NAME, self::NAME . '_FILE'] as $name) {
            putenv($name);
            unset($_ENV[$name]);
        }
    }
}
