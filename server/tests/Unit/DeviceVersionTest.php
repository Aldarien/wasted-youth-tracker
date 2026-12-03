<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Entity\Device;

final class DeviceVersionTest extends TestCase
{
    private function device(?string $version): Device
    {
        return new Device(1, 'pc', 'KEY', null, 1, 2, 3, null, $version);
    }

    public function testOlderIsFlaggedNewerOrEqualIsNot(): void
    {
        $this->assertTrue($this->device('0.1.9')->isOlderThan('0.1.10'), 'compared by number, not as text');
        $this->assertTrue($this->device('0.1.5')->isOlderThan('0.2.0'));
        $this->assertFalse($this->device('0.1.10')->isOlderThan('0.1.10'));
        $this->assertFalse($this->device('0.2.0')->isOlderThan('0.1.10'));
    }

    public function testUnknownVersionsAreNeverFlagged(): void
    {
        $this->assertFalse($this->device(null)->isOlderThan('0.1.10'), 'a client that never reported is not called outdated');
        $this->assertFalse($this->device('0.1.5')->isOlderThan(null), 'nothing on offer to compare with');
    }
}