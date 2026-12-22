<?php

namespace Zieren\WYT\Application\Command;

final class RevokeParentTokenCommand implements Command
{
    public function __construct(public readonly int $id)
    {
    }
}
