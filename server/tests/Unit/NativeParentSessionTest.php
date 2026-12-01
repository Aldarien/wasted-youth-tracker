<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Infrastructure\Http\NativeParentSession;

final class NativeParentSessionTest extends TestCase
{
    public function testCookieIsHttpOnlyLaxAndSessionScoped(): void
    {
        $options = NativeParentSession::cookieOptions(false);

        $this->assertTrue($options['httponly']);
        $this->assertSame('Lax', $options['samesite']);
        $this->assertSame(0, $options['lifetime']);
        $this->assertSame('/', $options['path']);
        $this->assertFalse($options['secure']);
    }

    public function testCookieIsSecureOverTls(): void
    {
        $this->assertTrue(NativeParentSession::cookieOptions(true)['secure']);
    }

    public function testNoParentWithoutSessionData(): void
    {
        $_SESSION = [];
        $this->assertNull((new NativeParentSession())->parentId());
    }

    public function testParentIdReadFromSessionData(): void
    {
        $_SESSION = ['parent_id' => 7];
        $this->assertSame(7, (new NativeParentSession())->parentId());
        $_SESSION = [];
    }
}
