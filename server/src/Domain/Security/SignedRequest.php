<?php

namespace Zieren\WYT\Domain\Security;

/**
 * The parts of an HTTP request covered by a v1 signature (docs/api/v1.md section 3).
 * `target` is the request target exactly as sent: path plus "?query" when present.
 */
final class SignedRequest
{
    public const VERSION_LINE = 'WYT-V1';

    private function __construct(
        public readonly string $method,
        public readonly string $target,
        public readonly string $timestamp,
        public readonly string $nonce,
        public readonly string $body,
        public readonly string $signature,
    ) {
    }

    /**
     * Step 1 of the server verification: all headers present and well formed.
     *
     * @throws SignatureException signature_missing or signature_malformed
     */
    public static function fromHeaders(
        string $method,
        string $target,
        string $body,
        ?string $timestamp,
        ?string $nonce,
        ?string $signature,
    ): self {
        if ($timestamp === null || $timestamp === '' || $nonce === null || $nonce === ''
            || $signature === null || $signature === '') {
            throw new SignatureException(SignatureException::MISSING, 'Missing X-WYT signature headers.');
        }
        if (preg_match('/^[0-9]{1,15}$/', $timestamp) !== 1) {
            throw new SignatureException(SignatureException::MALFORMED, 'X-WYT-Timestamp is not an integer.');
        }
        $nonceBytes = Base64Url::decode($nonce);
        if ($nonceBytes === null || strlen($nonceBytes) < 16 || strlen($nonceBytes) > 64) {
            throw new SignatureException(SignatureException::MALFORMED, 'X-WYT-Nonce must be 16 to 64 bytes, base64url.');
        }
        $signatureBytes = Base64Url::decode($signature);
        if ($signatureBytes === null || strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new SignatureException(SignatureException::MALFORMED, 'X-WYT-Signature must be 64 bytes, base64url.');
        }
        return new self(strtoupper($method), $target, $timestamp, $nonce, $body, $signatureBytes);
    }

    public function timestampSeconds(): int
    {
        return (int)$this->timestamp;
    }

    /** The exact byte string that is signed. Used by the verifier and by test signers. */
    public static function canonicalString(
        string $method,
        string $target,
        string $timestamp,
        string $nonce,
        string $body,
    ): string {
        return implode("\n", [
            self::VERSION_LINE,
            strtoupper($method),
            $target,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);
    }

    public function canonical(): string
    {
        return self::canonicalString($this->method, $this->target, $this->timestamp, $this->nonce, $this->body);
    }
}
