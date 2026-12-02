<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\Push\NtfyPushSender;
use Zieren\WYT\Infrastructure\Push\NtfySettings;

final class NtfySettingsTest extends TestCase
{
    private const VARS = ['NTFY_URL', 'NTFY_TOKEN', 'NTFY_TOKEN_FILE', 'NTFY_USERNAME', 'NTFY_PASSWORD',
        'NTFY_PASSWORD_FILE', 'NTFY_TIMEOUT_SECONDS', 'NTFY_PRIORITY'];

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        foreach ($this->files as $f) {
            @unlink($f);
        }
    }

    private function clear(): void
    {
        foreach (self::VARS as $v) {
            unset($_ENV[$v]);
            putenv($v);
        }
    }

    private function set(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }

    private function load(): ?NtfySettings
    {
        return NtfySettings::fromConfig(new EnvironmentConfig());
    }

    public function testOffWhenUrlUnset(): void
    {
        $this->assertNull($this->load());
    }

    public function testDefaults(): void
    {
        $this->set('NTFY_URL', 'https://ntfy.vm.internal/wyt-alerts');
        $s = $this->load();
        $this->assertNotNull($s);
        $this->assertSame(10, $s->timeoutSeconds);
        $this->assertSame(3, $s->priority);
        $this->assertSame('', $s->token);
    }

    public function testTokenFromFile(): void
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'ntfy');
        $this->files[] = $f;
        file_put_contents($f, "tk_abc\n");
        $this->set('NTFY_URL', 'http://ntfy:80/wyt');
        $this->set('NTFY_TOKEN_FILE', $f);
        $this->set('NTFY_PRIORITY', '4');
        $this->set('NTFY_TIMEOUT_SECONDS', '3');
        $s = $this->load();
        $this->assertNotNull($s);
        $this->assertSame('tk_abc', $s->token);
        $this->assertSame(4, $s->priority);
        $this->assertSame(3, $s->timeoutSeconds);
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function invalid(): array
    {
        return [
            'token without url' => [['NTFY_TOKEN' => 'x'], 'NTFY_URL is not'],
            'ftp scheme' => [['NTFY_URL' => 'ftp://h/t'], 'http(s)'],
            'no scheme' => [['NTFY_URL' => 'ntfy.example/t'], 'http(s)'],
            'credentials in url' => [['NTFY_URL' => 'https://u:p@h/t'], 'credentials'],
            'no topic' => [['NTFY_URL' => 'https://h/'], 'topic'],
            'token and basic' => [['NTFY_URL' => 'https://h/t', 'NTFY_TOKEN' => 'x', 'NTFY_USERNAME' => 'u', 'NTFY_PASSWORD' => 'p'], 'not both'],
            'username only' => [['NTFY_URL' => 'https://h/t', 'NTFY_USERNAME' => 'u'], 'together'],
            'priority 6' => [['NTFY_URL' => 'https://h/t', 'NTFY_PRIORITY' => '6'], 'between 1 and 5'],
            'timeout 0' => [['NTFY_URL' => 'https://h/t', 'NTFY_TIMEOUT_SECONDS' => '0'], 'positive'],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('invalid')]
    public function testInvalidSettingsAreRejected(array $env, string $message): void
    {
        foreach ($env as $k => $v) {
            $this->set($k, $v);
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->load();
    }

    public function testHeaderValuesAreOneLineAndUtf8Safe(): void
    {
        $this->assertSame('Limit reached', NtfyPushSender::headerValue("Limit\r\nreached"));
        $encoded = NtfyPushSender::headerValue("Límite de Ñandú");
        $this->assertStringStartsWith('=?UTF-8?B?', $encoded);
        $this->assertSame("Límite de Ñandú", base64_decode(substr($encoded, 10, -2)));
    }
}
