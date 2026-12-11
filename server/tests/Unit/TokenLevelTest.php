<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Security\TokenLevel;

final class TokenLevelTest extends TestCase
{
    public function testEachLevelIncludesTheOnesBeforeIt(): void
    {
        $this->assertTrue(TokenLevel::Manage->allows(TokenLevel::Daily));
        $this->assertTrue(TokenLevel::Daily->allows(TokenLevel::Read));
        $this->assertTrue(TokenLevel::Read->allows(TokenLevel::Read));
        $this->assertFalse(TokenLevel::Read->allows(TokenLevel::Daily));
        $this->assertFalse(TokenLevel::Daily->allows(TokenLevel::Manage));
    }
}
