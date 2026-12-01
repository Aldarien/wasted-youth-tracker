<?php

namespace Zieren\WYT\Domain\Security;

use Zieren\WYT\Domain\Exception\DomainException;

/** A v1 request signature check failed. `errorCode` is the stable API error code. */
final class SignatureException extends DomainException
{
    public const MISSING = 'signature_missing';
    public const MALFORMED = 'signature_malformed';
    public const TIMESTAMP_OUT_OF_WINDOW = 'timestamp_out_of_window';
    public const BAD_SIGNATURE = 'bad_signature';
    public const NONCE_REPLAYED = 'nonce_replayed';
    public const UNKNOWN_DEVICE = 'unknown_device';
    public const DEVICE_REVOKED = 'device_revoked';

    public function __construct(public readonly string $errorCode, string $message, public readonly ?int $serverTime = null)
    {
        parent::__construct($message);
    }
}
