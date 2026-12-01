<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Infrastructure\Security\PasswordHasher;

final class PasswordHasherTest extends TestCase
{
    private const FAST = ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1];

    public function testHashIsArgon2idAndVerifies(): void
    {
        $hasher = new PasswordHasher(self::FAST);
        $hash = $hasher->hash('correct horse');

        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue($hasher->verify('correct horse', $hash));
        $this->assertFalse($hasher->verify('wrong horse', $hash));
        $this->assertFalse($hasher->verify('', $hash));
    }

    public function testHashesAreSalted(): void
    {
        $hasher = new PasswordHasher(self::FAST);

        $this->assertNotSame($hasher->hash('same'), $hasher->hash('same'));
    }

    public function testNeedsRehashWhenCostsChange(): void
    {
        $old = (new PasswordHasher(self::FAST))->hash('pw');
        $stronger = new PasswordHasher(['memory_cost' => 2048, 'time_cost' => 2, 'threads' => 1]);

        $this->assertFalse((new PasswordHasher(self::FAST))->needsRehash($old));
        $this->assertTrue($stronger->needsRehash($old));
    }

    public function testNeedsRehashForNonArgonHash(): void
    {
        $this->assertTrue((new PasswordHasher(self::FAST))->needsRehash(password_hash('pw', PASSWORD_BCRYPT)));
    }
}
