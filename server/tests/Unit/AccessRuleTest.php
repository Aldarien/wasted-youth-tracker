<?php

namespace Zieren\WYT\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ValueObject\AccessRule;

final class AccessRuleTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function sites(): array
    {
        return [
            'plain host' => ['youtube.com', 'youtube.com'],
            'upper case and www' => ['WWW.YouTube.com', 'youtube.com'],
            'pasted url with query' => ['https://www.youtube.com/watch?v=abc#t=1', 'youtube.com/watch'],
            'one part of a site' => ['youtube.com/shorts/', 'youtube.com/shorts'],
            'port and user info' => ['http://me:pw@example.org:8080/a/b?x=1', 'example.org/a/b'],
            'trailing dot' => ['example.org.', 'example.org'],
            'subdomain' => ['m.example.co.uk', 'm.example.co.uk'],
        ];
    }

    #[DataProvider('sites')]
    public function testSitesAreNormalized(string $input, string $expected): void
    {
        $this->assertSame($expected, (new AccessRule('site', 'block', $input))->pattern);
    }

    /** @return array<string, array{string}> */
    public static function badSites(): array
    {
        return [
            'empty' => [''],
            'no dot' => ['localhost'],
            'spaces' => ['you tube.com'],
            'bad characters' => ['exa<mple>.com'],
            'underscore host' => ['my_site.com'],
            'bad path' => ['example.com/a b'],
        ];
    }

    #[DataProvider('badSites')]
    public function testBadSitesAreRefused(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AccessRule('site', 'block', $input);
    }

    public function testAppsAreNormalized(): void
    {
        $this->assertSame('spotify.exe', (new AccessRule('app', 'block', ' Spotify '))->pattern);
        $this->assertSame('spotify.exe', (new AccessRule('app', 'allow', 'C:\\Users\\k\\AppData\\Spotify.EXE'))->pattern);
        $this->assertSame('my game.exe', (new AccessRule('app', 'block', 'my game.exe'))->pattern);
    }

    public function testBadAppsAreRefused(): void
    {
        foreach (['', '..', 'a;b.exe', 'x.bat', '.exe'] as $bad) {
            try {
                new AccessRule('app', 'block', $bad);
                $this->fail("'$bad' must be refused");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testKindAndModeAreChecked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AccessRule('page', 'block', 'a.com');
    }

    public function testTheConfigKeyIsStableAndRecognizable(): void
    {
        $a = new AccessRule('site', 'block', 'YouTube.com');
        $b = new AccessRule('site', 'block', 'https://www.youtube.com/');
        $this->assertSame($a->configKey(), $b->configKey(), 'the same site always has the same key (no duplicates)');
        $this->assertTrue(AccessRule::isKey($a->configKey(), 'block', 'site'));
        $this->assertFalse(AccessRule::isKey($a->configKey(), 'allow', 'site'));
        $this->assertFalse(AccessRule::isKey('ignore_process1', 'block', 'site'));
        $this->assertNotSame($a->configKey(), (new AccessRule('site', 'allow', 'youtube.com'))->configKey());
    }
}
