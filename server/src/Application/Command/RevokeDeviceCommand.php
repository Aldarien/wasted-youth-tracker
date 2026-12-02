<?php

namespace Zieren\WYT\Application\Command;

final class RevokeDeviceCommand implements Command
{
    public function __construct(public readonly int $deviceId)
    {
    }
}
