<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/** Revokes a device: its key is rejected from now on and any unused enrollment token is useless. */
final class RevokeDeviceHandler
{
    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly Clock $clock
    ) {
    }

    /** @throws InvalidArgumentException when the device does not exist */
    public function __invoke(RevokeDeviceCommand $command): void
    {
        if ($this->devices->findById($command->deviceId) === null) {
            throw new InvalidArgumentException('Unknown device: ' . $command->deviceId);
        }
        $this->devices->revoke($command->deviceId, $this->clock->now()->getTimestamp());
    }
}
