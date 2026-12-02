<?php

namespace Zieren\WYT\Application\Command;

/** Hides the client error shown for a child until the client reports a different one. */
final class DismissClientErrorCommand implements Command
{
    public function __construct(public readonly string $userId)
    {
    }
}
