<?php

namespace Zieren\WYT\Application\Command;

/** Maps a Windows account on a device to a child: from now on its activity counts for that child. */
final class AssignDeviceAccountCommand implements Command
{
    public function __construct(
        public readonly int $accountId,
        public readonly string $userId
    ) {
    }
}
