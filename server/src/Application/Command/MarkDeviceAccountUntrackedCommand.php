<?php

namespace Zieren\WYT\Application\Command;

/** Marks a Windows account as "parent / untracked": accepted, nothing recorded, no limits. */
final class MarkDeviceAccountUntrackedCommand implements Command
{
    public function __construct(public readonly int $accountId)
    {
    }
}
