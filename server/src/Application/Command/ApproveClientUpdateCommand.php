<?php

namespace Zieren\WYT\Application\Command;

final class ApproveClientUpdateCommand implements Command
{
    public function __construct(public readonly int $deviceId)
    {
    }
}
