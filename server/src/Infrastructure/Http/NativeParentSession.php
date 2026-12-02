<?php

namespace Zieren\WYT\Infrastructure\Http;

use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;

/** PHP native sessions with hardened cookie flags. */
final class NativeParentSession implements ParentSessionInterface
{
    public const COOKIE_NAME = 'WYTSESSID';
    private const KEY = 'parent_id';
    private const CSRF_KEY = 'csrf_token';
    public const LIFETIME_SECONDS = 28800;

    public function __construct(private readonly ?\SessionHandlerInterface $handler = null)
    {
    }

    /**
     * Cookie options: HttpOnly and SameSite=Lax always; Secure when the request came over TLS.
     *
     * @return array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}
     */
    public static function cookieOptions(bool $secure): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    public function start(ServerRequestInterface $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if ($this->handler !== null) {
            // Database-backed sessions (SESSION_DRIVER=database); registered before session_start().
            session_set_save_handler($this->handler, true);
        }
        session_name(self::COOKIE_NAME);
        session_set_cookie_params(self::cookieOptions(SecurityHeadersMiddleware::isSecure($request)));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) self::LIFETIME_SECONDS);
        session_start();
    }

    public function parentId(): ?int
    {
        $id = $_SESSION[self::KEY] ?? null;
        return is_int($id) ? $id : null;
    }

    public function csrfToken(): string
    {
        $token = $_SESSION[self::CSRF_KEY] ?? null;
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF_KEY] = $token;
        }
        return $token;
    }

    public function login(int $parentId): void
    {
        // Fresh id on privilege change defeats session fixation; drop the old session data.
        session_regenerate_id(true);
        $_SESSION = [self::KEY => $parentId];
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        if (!headers_sent()) {
            $options = self::cookieOptions(false);
            setcookie(self::COOKIE_NAME, '', [
                'expires' => time() - 3600,
                'path' => $options['path'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
