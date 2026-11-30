<?php

namespace Zieren\WYT\Domain\Security;

/** Unpadded base64url (RFC 4648 section 5), as used by the v1 API headers and keys. */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Strict decode: alphabet only, no padding. Returns null when not valid. */
    public static function decode(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);
        if ($decoded === false || self::encode($decoded) !== $text) {
            return null;
        }
        return $decoded;
    }
}
