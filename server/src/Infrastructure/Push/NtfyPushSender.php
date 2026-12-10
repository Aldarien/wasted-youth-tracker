<?php

namespace Zieren\WYT\Infrastructure\Push;

use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSendException;
use Zieren\WYT\Domain\Notification\PushSender;

/**
 * Publishes to ntfy with a plain HTTP POST (PHP streams, no extra dependency): the body is the
 * message, Title/Priority/Tags/Authorization are headers. Exception messages never contain the
 * token or password.
 */
final class NtfyPushSender implements PushSender
{
    public function __construct(private readonly NtfySettings $settings)
    {
    }

    public function send(PushMessage $message): void
    {
        $s = $this->settings;
        $headers = [
            'Title: ' . self::headerValue($message->title),
            'Priority: ' . $message->priority,
            'Content-Type: text/plain; charset=utf-8',
        ];
        $tags = array_values(array_filter(array_map(
            static fn (string $t): string => preg_replace('/[^A-Za-z0-9_+-]/', '', $t) ?? '',
            $message->tags
        ), static fn (string $t): bool => $t !== ''));
        if ($tags !== []) {
            $headers[] = 'Tags: ' . implode(',', $tags);
        }
        if ($s->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $s->token;
        } elseif ($s->username !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($s->username . ':' . $s->password);
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $message->body,
            'timeout' => $s->timeoutSeconds,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        // PHP says why (name lookup, refused, certificate) only in warnings: collect them.
        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;
            return true;
        });
        try {
            $response = file_get_contents($s->url, false, $context);
        } finally {
            restore_error_handler();
        }
        if ($response === false) {
            throw new PushSendException('ntfy request failed (server unreachable, timed out or TLS error)'
                . self::reason($warnings, [$s->url, $s->token, $s->password]) . '.');
        }
        $status = self::statusCode($http_response_header);
        if ($status < 200 || $status >= 300) {
            throw new PushSendException('ntfy answered HTTP ' . $status . '.');
        }
    }

    /**
     * The warnings as one line, without the topic URL or any secret.
     *
     * @param list<string> $warnings
     * @param list<string> $secrets
     */
    private static function reason(array $warnings, array $secrets): string
    {
        $parts = [];
        foreach ($warnings as $warning) {
            $warning = (string) preg_replace('/^file_get_contents\(.*?\): /', '', $warning);
            $warning = str_replace(array_values(array_filter($secrets)), '[hidden]', $warning);
            $parts[] = trim((string) preg_replace('/\s+/', ' ', $warning));
        }
        $parts = array_unique($parts);
        return $parts === [] ? '' : ': ' . substr(implode('; ', $parts), 0, 500);
    }

    /** One line, and RFC 2047 encoded when it is not plain ASCII (ntfy decodes that). */
    public static function headerValue(string $value): string
    {
        $value = trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));
        if (preg_match('/^[\x20-\x7e]*$/', $value) === 1) {
            return $value;
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /** @param array<int, string> $headers */
    private static function statusCode(array $headers): int
    {
        $status = 0;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }
}
