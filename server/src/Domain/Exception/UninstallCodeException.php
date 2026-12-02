<?php

namespace Zieren\WYT\Domain\Exception;

/** An uninstall code cannot be redeemed. `errorCode` is the stable API error code. */
final class UninstallCodeException extends DomainException
{
    /** Wrong, none issued, already used or burned by too many wrong attempts. */
    public const INVALID = 'uninstall_code_invalid';
    /** The right code, but past its 30 minutes. */
    public const EXPIRED = 'uninstall_code_expired';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
