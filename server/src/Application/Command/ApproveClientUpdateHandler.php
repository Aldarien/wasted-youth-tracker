<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\ClientUpdateService;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/** A parent lets one PC install the client version that is on offer right now. */
final class ApproveClientUpdateHandler
{
    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly ClientUpdateService $updates
    ) {
    }

    /** @throws InvalidArgumentException when the PC cannot be updated this way */
    public function __invoke(ApproveClientUpdateCommand $command): void
    {
        $device = $this->devices->findById($command->deviceId);
        if ($device === null || $device->isRevoked()) {
            throw new InvalidArgumentException('Unknown device: ' . $command->deviceId);
        }
        $version = $this->updates->availableVersion();
        if ($version === null || !$device->isOlderThan($version)) {
            throw new InvalidArgumentException('There is no newer version for this PC.');
        }
        if (!ClientUpdateService::canSelfUpdate($device->clientVersion)) {
            throw new InvalidArgumentException('This PC must be updated by hand once.');
        }
        $this->devices->approveUpdate($command->deviceId, $version);
    }
}
