<?php

namespace Zieren\WYT\Domain\Exception;

/** An enrollment token cannot be redeemed. `errorCode` is the stable API error code. */
final class EnrollmentTokenException extends DomainException
{
    public const INVALID = 'token_invalid';
    public const EXPIRED = 'token_expired';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
