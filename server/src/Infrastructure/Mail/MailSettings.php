<?php

namespace Zieren\WYT\Infrastructure\Mail;

use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;

/**
 * SMTP and recipient settings from the environment (SMTP_PASSWORD may come from SMTP_PASSWORD_FILE).
 * Email is configured when SMTP_HOST, MAIL_FROM and MAIL_TO are all set.
 */
final class MailSettings
{
    public const ENCRYPTION_NONE = 'none';
    public const ENCRYPTION_STARTTLS = 'starttls';
    public const ENCRYPTION_TLS = 'tls';

    /** @param list<string> $to */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly string $username,
        public readonly string $password,
        public readonly string $from,
        public readonly array $to,
        public readonly int $timeoutSeconds = 15
    ) {
    }

    public static function fromConfig(EnvironmentConfig $config): ?self
    {
        $host = $config->getString('SMTP_HOST', '') ?? '';
        $from = $config->getString('MAIL_FROM', '') ?? '';
        $to = array_values(array_filter(array_map(
            'trim',
            explode(',', $config->getString('MAIL_TO', '') ?? '')
        ), static fn (string $a): bool => $a !== ''));
        if ($host === '' || $from === '' || $to === []) {
            return null;
        }
        $encryption = strtolower($config->getString('SMTP_ENCRYPTION', self::ENCRYPTION_STARTTLS) ?? self::ENCRYPTION_STARTTLS);
        if (!in_array($encryption, [self::ENCRYPTION_NONE, self::ENCRYPTION_STARTTLS, self::ENCRYPTION_TLS], true)) {
            throw new \RuntimeException('SMTP_ENCRYPTION must be none, starttls or tls, got: ' . $encryption);
        }
        foreach ([$from, ...$to] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Not a valid email address in MAIL_FROM/MAIL_TO: ' . $address);
            }
        }
        $defaultPort = match ($encryption) {
            self::ENCRYPTION_TLS => 465,
            self::ENCRYPTION_NONE => 25,
            default => 587,
        };
        return new self(
            $host,
            $config->getPositiveInt('SMTP_PORT', $defaultPort),
            $encryption,
            $config->getString('SMTP_USERNAME', '') ?? '',
            $config->getString('SMTP_PASSWORD', '') ?? '',
            $from,
            $to,
            $config->getPositiveInt('SMTP_TIMEOUT_SECONDS', 15)
        );
    }
}
