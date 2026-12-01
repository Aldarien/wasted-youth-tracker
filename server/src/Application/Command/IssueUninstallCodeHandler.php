<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\IssuedUninstallCodes;
use Zieren\WYT\Application\Service\UninstallCodeService;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

final class IssueUninstallCodeHandler
{
    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly UninstallCodeService $codes,
        private readonly IssuedUninstallCodes $issued
    ) {
    }

    /** @throws InvalidArgumentException with a presentable message when the device cannot be uninstalled */
    public function __invoke(IssueUninstallCodeCommand $command): void
    {
        $device = $this->devices->findById($command->deviceId);
        if ($device === null) {
            throw new InvalidArgumentException('Unknown device: ' . $command->deviceId);
        }
        if ($device->publicKey === null || $device->isRevoked()) {
            throw new InvalidArgumentException('Only an enrolled device that is still active has a client to uninstall.');
        }
        $this->issued->remember($command->deviceId, $this->codes->issue($command->deviceId));
    }
}
