<?php

namespace Zieren\WYT\Infrastructure\Config;

use RuntimeException;

/**
 * How the admin UI is protected.
 *  - proxy:   no application login; access control is left to a reverse proxy (legacy behaviour).
 *  - session: parents sign in with a username and password (/login, /logout, /setup).
 */
enum AuthMode: string
{
    case Proxy = 'proxy';
    case Session = 'session';

    public static function fromConfig(EnvironmentConfig $config): self
    {
        $value = strtolower(trim((string) $config->getString('AUTH_MODE', self::Proxy->value)));
        return self::tryFrom($value)
            ?? throw new RuntimeException("Environment variable AUTH_MODE must be 'session' or 'proxy', got: {$value}");
    }
}
