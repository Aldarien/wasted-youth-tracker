<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zieren\WYT\Infrastructure\Config\AppTimezone;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;

final class AppTimezoneTest extends TestCase
{
    private string $previousZone;

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
        unset($_ENV[AppTimezone::VARIABLE]);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        unset($_ENV[AppTimezone::VARIABLE]);
    }

    public function testNothingChangesWithoutTheSetting(): void
    {
        date_default_timezone_set('UTC');

        $this->assertNull(AppTimezone::apply(new EnvironmentConfig()));
        $this->assertNull(AppTimezone::problem(new EnvironmentConfig()));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function testTheConfiguredZoneBecomesTheDefaultAndShiftsDisplayedTimes(): void
    {
        date_default_timezone_set('UTC');
        $_ENV[AppTimezone::VARIABLE] = 'America/Santiago';

        $this->assertSame('America/Santiago', AppTimezone::apply(new EnvironmentConfig()));

        $this->assertSame('America/Santiago', date_default_timezone_get());
        // 2025-07-01 15:00 UTC is 11:00 in Santiago (UTC-4 in winter).
        $this->assertSame('2025-07-01 11:00', date('Y-m-d H:i', gmmktime(15, 0, 0, 7, 1, 2025)));
        $this->assertSame('America/Santiago', (new \DateTimeImmutable())->getTimezone()->getName());
    }

    public function testAnUnknownZoneIsReportedAndRefused(): void
    {
        $_ENV[AppTimezone::VARIABLE] = 'Mars/Olympus';

        $this->assertStringContainsString('Mars/Olympus', (string) AppTimezone::problem(new EnvironmentConfig()));
        $this->expectException(RuntimeException::class);
        AppTimezone::apply(new EnvironmentConfig());
    }
}
