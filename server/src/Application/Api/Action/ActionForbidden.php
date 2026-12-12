<?php

namespace Zieren\WYT\Application\Api\Action;

/** The caller's level is too low for the action, or the action is never run by a token. */
final class ActionForbidden extends \RuntimeException
{
    public function __construct(public readonly string $action)
    {
        parent::__construct('This action is not allowed for this token.');
    }
}
