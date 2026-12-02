<?php

namespace Zieren\WYT\Domain\Exception;

/** Deliberately generic: never says whether the username or the password was wrong. */
final class InvalidCredentialsException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Invalid username or password.');
    }
}
