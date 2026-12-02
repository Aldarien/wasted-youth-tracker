<?php

namespace Zieren\WYT\Application\Command;

/**
 * A parent asks for the code that lets the Windows client of one device be uninstalled. The code
 * is not part of the command (commands are audited): the handler leaves it in IssuedUninstallCodes.
 */
final class IssueUninstallCodeCommand implements Command
{
    public function __construct(public readonly int $deviceId)
    {
    }
}
