<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\CsrfTokenService;
use Zieren\WYT\Infrastructure\Http\NativeParentSession;
use Zieren\WYT\Tests\Support\ArrayParentSession;

final class CsrfTokenServiceTest extends TestCase
{
    public function testTokenIsStablePerSession(): void
    {
        $service = new CsrfTokenService(new ArrayParentSession());

        $this->assertSame($service->token(), $service->token());
        $this->assertGreaterThanOrEqual(32, strlen($service->token()));
    }

    public function testDifferentSessionsGetDifferentTokens(): void
    {
        $a = new CsrfTokenService(new ArrayParentSession());
        $b = new CsrfTokenService(new ArrayParentSession());

        $this->assertNotSame($a->token(), $b->token());
    }

    public function testOnlyTheSessionTokenIsValid(): void
    {
        $service = new CsrfTokenService(new ArrayParentSession());

        $this->assertTrue($service->isValid($service->token()));
        $this->assertFalse($service->isValid('wrong'));
        $this->assertFalse($service->isValid($service->token() . 'x'));
        $this->assertFalse($service->isValid(''));
        $this->assertFalse($service->isValid(null));
        $this->assertFalse($service->isValid(['a']));
    }

    public function testFieldEmbedsTheTokenInAHiddenInput(): void
    {
        $service = new CsrfTokenService(new ArrayParentSession());

        $this->assertSame(
            '<input type="hidden" name="_csrf" value="' . $service->token() . '">',
            $service->field()
        );
    }

    public function testNativeSessionCreatesAndKeepsTheToken(): void
    {
        $_SESSION = [];
        $session = new NativeParentSession();

        $first = $session->csrfToken();

        $this->assertSame(64, strlen($first));
        $this->assertSame($first, $session->csrfToken());
        $this->assertSame($first, $_SESSION['csrf_token']);
        $_SESSION = [];
    }
}
