<?php

namespace Zieren\WYT\Application\Command;

/** Unmaps a Windows account: it waits for a parent's decision again. Other accounts and the device key are untouched. */
final class UnassignDeviceAccountCommand implements Command
{
    public function __construct(public readonly int $accountId)
    {
    }
}
