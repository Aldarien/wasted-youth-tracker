<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\UninstallCodeService;

final class UninstallCodeServiceTest extends TestCase
{
    public function testNormalizeIgnoresCaseDashesAndSpaces(): void
    {
        $this->assertSame('K7QM29XWPD', UninstallCodeService::normalize(' k7qm2-9xwpd '));
        $this->assertSame('K7QM29XWPD', UninstallCodeService::normalize('K7QM2 9XWPD'));
    }

    public function testNormalizeCapsHugeInput(): void
    {
        $this->assertLessThanOrEqual(64, strlen(UninstallCodeService::normalize(str_repeat('A', 100000))));
    }

    public function testHashIsSaltedWithTheDevice(): void
    {
        $this->assertNotSame(
            UninstallCodeService::hash(1, 'K7QM29XWPD'),
            UninstallCodeService::hash(2, 'K7QM29XWPD')
        );
        $this->assertSame(64, strlen(UninstallCodeService::hash(1, 'K7QM29XWPD')));
    }
}
