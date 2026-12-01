<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\EnrollmentTokenService;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

final class AddDeviceHandler
{
    public const MAX_NAME_LENGTH = 100;

    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly UserRepositoryInterface $users,
        private readonly EnrollmentTokenService $tokens,
        private readonly IssuedEnrollmentTokens $issued,
        private readonly TransactionManagerInterface $transactions,
        private readonly Clock $clock
    ) {
    }

    /** @throws InvalidArgumentException with a user-presentable message for invalid input */
    public function __invoke(AddDeviceCommand $command): void
    {
        $name = trim($command->name);
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Device name must be at most ' . self::MAX_NAME_LENGTH . ' characters.');
        }
        $userId = $command->defaultUserId === null || trim($command->defaultUserId) === ''
            ? null
            : trim($command->defaultUserId);
        if ($userId !== null && $this->users->findById($userId) === null) {
            throw new InvalidArgumentException('Unknown child: ' . $userId);
        }

        $this->transactions->run(function () use ($name, $userId): void {
            $device = $this->devices->add(new Device(
                null,
                $name,
                null,
                $userId,
                $this->clock->now()->getTimestamp()
            ));
            if ($device->id === null) {
                throw new \LogicException('Device was stored without an id.');
            }
            $this->issued->remember($device->id, $this->tokens->issue($device->id));
        });
    }
}
