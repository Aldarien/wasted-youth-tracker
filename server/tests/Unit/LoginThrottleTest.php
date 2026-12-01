<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\LoginThrottle;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\InMemoryLoginAttempts;

final class LoginThrottleTest extends TestCase
{
    private FrozenClock $clock;
    private InMemoryLoginAttempts $attempts;
    private LoginThrottle $throttle;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('@1000000'));
        $this->attempts = new InMemoryLoginAttempts();
        $this->throttle = new LoginThrottle($this->attempts, $this->clock, 3, 600);
    }

    private function failTimes(int $times, string $user = 'mum', string $ip = '10.0.0.1'): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->throttle->recordFailure($user, $ip);
        }
    }

    public function testNotLockedBelowTheLimit(): void
    {
        $this->failTimes(2);

        $this->assertFalse($this->throttle->isLocked('mum', '10.0.0.1'));
    }

    public function testLockedAtTheLimit(): void
    {
        $this->failTimes(3);

        $this->assertTrue($this->throttle->isLocked('mum', '10.0.0.1'));
    }

    public function testLockoutIsPerUsernameAndIp(): void
    {
        $this->failTimes(3);

        $this->assertFalse($this->throttle->isLocked('dad', '10.0.0.1'));
        $this->assertFalse($this->throttle->isLocked('mum', '10.0.0.2'));
    }

    public function testUsernameIsCaseAndWhitespaceInsensitive(): void
    {
        $this->failTimes(3, 'Mum');

        $this->assertTrue($this->throttle->isLocked(' mum ', '10.0.0.1'));
    }

    public function testLockLiftsWhenFailuresLeaveTheWindow(): void
    {
        $this->failTimes(3);
        $this->clock->advance(599);
        $this->assertTrue($this->throttle->isLocked('mum', '10.0.0.1'));

        $this->clock->advance(2);

        $this->assertFalse($this->throttle->isLocked('mum', '10.0.0.1'));
    }

    public function testSlidingWindowOnlyCountsRecentFailures(): void
    {
        $this->failTimes(2);
        $this->clock->advance(601);
        $this->failTimes(2);

        $this->assertFalse($this->throttle->isLocked('mum', '10.0.0.1'));
    }

    public function testSuccessClearsTheFailures(): void
    {
        $this->failTimes(3);

        $this->throttle->recordSuccess('mum', '10.0.0.1');

        $this->assertFalse($this->throttle->isLocked('mum', '10.0.0.1'));
    }

    public function testExpiredFailuresArePurged(): void
    {
        $this->failTimes(1);
        $this->clock->advance(700);
        $this->failTimes(1);

        $this->assertCount(1, $this->attempts->rows);
    }
}
