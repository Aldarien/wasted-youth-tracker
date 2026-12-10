<?php

namespace Zieren\WYT\Application\ValueObject;

use InvalidArgumentException;

/**
 * One entry of a block or allow list: a site (host, optionally with a path: "youtube.com" or
 * "youtube.com/shorts") or an app (an executable name: "spotify.exe"). It is stored as a
 * config key/value pair (`block_site_<hash>` = pattern, global or per child) so that it travels
 * to the client with the rest of the settings and merges like them.
 *
 * Matching happens on the client (docs/api/v1.md "access"): a site rule matches the host and
 * every subdomain ("youtube.com" also matches "m.youtube.com"), a path rule also needs the page
 * path to start with it, an app rule matches the process name exactly (case-insensitive).
 */
final class AccessRule
{
    public const KIND_SITE = 'site';
    public const KIND_APP = 'app';
    public const MODE_BLOCK = 'block';
    public const MODE_ALLOW = 'allow';
    /** A temporary exception: allowed (even when blocked) until a time. */
    public const MODE_EXCEPT = 'except';
    public const MAX_EXCEPTION_MINUTES = 1440;

    public readonly string $pattern;

    /**
     * @param ?int $until unix time an exception ends; required for `except`, not allowed otherwise
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $mode,
        string $input,
        public readonly ?int $until = null
    ) {
        if (!in_array($kind, [self::KIND_SITE, self::KIND_APP], true)) {
            throw new InvalidArgumentException('The kind of an access rule is site or app.');
        }
        if (!in_array($mode, [self::MODE_BLOCK, self::MODE_ALLOW, self::MODE_EXCEPT], true)) {
            throw new InvalidArgumentException('The mode of an access rule is block, allow or except.');
        }
        if (($mode === self::MODE_EXCEPT) !== ($until !== null)) {
            throw new InvalidArgumentException('Only a temporary exception has an end time, and it needs one.');
        }
        $this->pattern = $kind === self::KIND_SITE ? self::normalizeSite($input) : self::normalizeApp($input);
    }

    /** What is stored under the key: the pattern, and for an exception `pattern|until`. */
    public function storedValue(): string
    {
        return $this->until === null ? $this->pattern : $this->pattern . '|' . $this->until;
    }

    /**
     * Splits a stored value into its pattern and end time (null for the permanent kinds).
     *
     * @return array{pattern: string, until: ?int}
     */
    public static function parseStored(string $value): array
    {
        $parts = explode('|', trim($value), 2);
        $until = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : null;
        return ['pattern' => trim($parts[0]), 'until' => $until];
    }

    /** The config key this rule is stored under, for example `block_site_1a2b3c4d`. */
    public function configKey(): string
    {
        return self::keyFor($this->mode, $this->kind, $this->pattern);
    }

    public static function keyFor(string $mode, string $kind, string $pattern): string
    {
        return $mode . '_' . $kind . '_' . substr(hash('sha256', $pattern), 0, 8);
    }

    /** True when `$key` is the config key of an access rule of this kind and mode. */
    public static function isKey(string $key, string $mode, string $kind): bool
    {
        return preg_match('/^' . $mode . '_' . $kind . '_[0-9a-f]{8}$/', $key) === 1;
    }

    /** The host (and path) a typed or pasted address stands for. */
    public static function normalizeSite(string $input): string
    {
        $text = strtolower(trim($input));
        $text = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $text) ?? $text; // scheme
        $text = preg_replace('#^[^/@]*@#', '', $text) ?? $text;            // user info
        $text = preg_split('/[?#]/', $text, 2)[0];                         // query and fragment
        $text = rtrim($text, '/');
        $parts = explode('/', $text, 2);
        $host = preg_replace('/:\d+$/', '', $parts[0]) ?? $parts[0];       // port
        $host = rtrim($host, '.');
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $path = isset($parts[1]) ? '/' . trim($parts[1], '/') : '';

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if ($host === '' || strlen($host) > 253 || preg_match("/^$label(?:\\.$label)+$/", $host) !== 1) {
            throw new InvalidArgumentException(
                'Enter a site like youtube.com (or youtube.com/shorts for one part of it).'
            );
        }
        if (strlen($path) > 200 || preg_match('#^(?:/[A-Za-z0-9._~%!$&\'()*+,;=:@-]+)*$#', $path) !== 1) {
            throw new InvalidArgumentException('The part after the site contains characters that are not allowed.');
        }
        return $host . $path;
    }

    private static function normalizeApp(string $input): string
    {
        $name = strtolower(trim($input));
        $name = preg_replace('#^.*[\\\\/]#', '', $name) ?? $name; // a pasted path: keep the file name
        if ($name !== '' && !str_contains($name, '.')) {
            $name .= '.exe';
        }
        if (preg_match('/^[a-z0-9][a-z0-9._ -]{0,98}\.exe$/', $name) !== 1) {
            throw new InvalidArgumentException('Enter the program file name, like spotify.exe.');
        }
        return $name;
    }
}
