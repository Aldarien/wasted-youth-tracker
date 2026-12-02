<?php

namespace Zieren\WYT\Application\Command;

/** Gives a child another name; everything recorded under the old name moves with it. */
final class RenameUserCommand implements Command
{
    public function __construct(public readonly string $userId, public readonly string $newId)
    {
    }
}
