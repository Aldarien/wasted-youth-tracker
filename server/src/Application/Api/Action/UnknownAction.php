<?php

namespace Zieren\WYT\Application\Api\Action;

/** The name is not in the action catalogue. */
final class UnknownAction extends \RuntimeException
{
    public function __construct(public readonly string $action)
    {
        parent::__construct('Unknown action.');
    }
}
