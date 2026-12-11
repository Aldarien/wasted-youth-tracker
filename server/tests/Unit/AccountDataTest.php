<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Read\AccountData;
use Zieren\WYT\Application\ViewModel\DeviceAccountView;

class AccountDataTest extends TestCase
{
    public function testAccountHasSnakeCaseKeysAndTheDeviceNameWhenGiven(): void
    {
        $view = (new DeviceAccountView(4, 1, 'S-1', 'guest', 'tracked', 'ana', 10, 20))->toArray();
        $expected = [
            'account_id' => 4,
            'device_id' => 1,
            'sid' => 'S-1',
            'name' => 'guest',
            'mode' => 'tracked',
            'child' => 'ana',
            'first_seen_at' => 10,
            'last_seen_at' => 20,
            'device' => 'Study PC',
        ];

        $this->assertSame($expected, AccountData::from($view + ['deviceName' => 'Study PC']));
        $this->assertSame(array_replace($expected, ['device' => null]), AccountData::from($view));
    }
}
