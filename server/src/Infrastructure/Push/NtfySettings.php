<?php

namespace Zieren\WYT\Infrastructure\Push;

use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;

/**
 * ntfy settings from the environment. Push is on when NTFY_URL (the full topic URL) is set.
 * NTFY_TOKEN (bearer) or NTFY_USERNAME + NTFY_PASSWORD (basic) authenticate; each secret may come
 * from its *_FILE variant. Never put credentials in the URL.
 */
final class NtfySettings
{
    public function __construct(
        public readonly string $url,
        public readonly string $token,
        public readonly string $username,
        public readonly string $password,
        public readonly int $timeoutSeconds,
        public readonly int $priority
    ) {
    }

    public static function fromConfig(EnvironmentConfig $config): ?self
    {
        $url = trim($config->getString('NTFY_URL', '') ?? '');
        $token = $config->getString('NTFY_TOKEN', '') ?? '';
        $username = $config->getString('NTFY_USERNAME', '') ?? '';
        $password = $config->getString('NTFY_PASSWORD', '') ?? '';
        if ($url === '') {
            if ($token !== '' || $username !== '' || $password !== '') {
                throw new \RuntimeException('NTFY_TOKEN / NTFY_USERNAME / NTFY_PASSWORD are set but NTFY_URL is not.');
            }
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new \RuntimeException('NTFY_URL must be an http(s) topic URL such as https://ntfy.example/wyt-alerts.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('NTFY_URL must not contain credentials: use NTFY_TOKEN or NTFY_USERNAME/NTFY_PASSWORD.');
        }
        if (trim($parts['path'] ?? '', '/') === '') {
            throw new \RuntimeException('NTFY_URL must include the topic, e.g. https://ntfy.example/wyt-alerts.');
        }
        if ($token !== '' && ($username !== '' || $password !== '')) {
            throw new \RuntimeException('Set either NTFY_TOKEN or NTFY_USERNAME/NTFY_PASSWORD, not both.');
        }
        if (($username === '') !== ($password === '')) {
            throw new \RuntimeException('NTFY_USERNAME and NTFY_PASSWORD must be set together.');
        }
        $priority = $config->getInt('NTFY_PRIORITY', 3) ?? 3;
        if ($priority < 1 || $priority > 5) {
            throw new \RuntimeException('NTFY_PRIORITY must be between 1 and 5, got: ' . $priority);
        }
        return new self(
            $url,
            $token,
            $username,
            $password,
            $config->getPositiveInt('NTFY_TIMEOUT_SECONDS', 10),
            $priority
        );
    }
}
