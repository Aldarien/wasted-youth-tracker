<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ParentTokenTest extends TestCase
{
    public function testIsUsableUntilTheSecondItExpires(): void
    {
        $token = new ParentToken(1, 1, 'laptop', TokenLevel::Read, 'hash', 100, 200);

        $this->assertTrue($token->isUsable(199));
        $this->assertFalse($token->isUsable(200));
    }

    public function testARevokedTokenIsNotUsable(): void
    {
        $token = new ParentToken(1, 1, 'laptop', TokenLevel::Read, 'hash', 100, 200, revokedAt: 150);

        $this->assertFalse($token->isUsable(160));
    }
}
