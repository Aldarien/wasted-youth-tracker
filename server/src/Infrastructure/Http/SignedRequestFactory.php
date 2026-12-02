<?php

namespace Zieren\WYT\Infrastructure\Http;

use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Domain\Security\SignedRequest;

/** Builds the signed part of a PSR-7 request from the X-WYT-* headers (docs/api/v1.md section 3). */
final class SignedRequestFactory
{
    public const HEADER_DEVICE = 'X-WYT-Device';
    public const HEADER_TIMESTAMP = 'X-WYT-Timestamp';
    public const HEADER_NONCE = 'X-WYT-Nonce';
    public const HEADER_SIGNATURE = 'X-WYT-Signature';

    /** @throws SignatureException signature_missing or signature_malformed */
    public static function fromRequest(ServerRequestInterface $request): SignedRequest
    {
        $uri = $request->getUri();
        $target = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
        return SignedRequest::fromHeaders(
            $request->getMethod(),
            $target,
            (string) $request->getBody(),
            self::header($request, self::HEADER_TIMESTAMP),
            self::header($request, self::HEADER_NONCE),
            self::header($request, self::HEADER_SIGNATURE)
        );
    }

    private static function header(ServerRequestInterface $request, string $name): ?string
    {
        return $request->hasHeader($name) ? $request->getHeaderLine($name) : null;
    }
}
