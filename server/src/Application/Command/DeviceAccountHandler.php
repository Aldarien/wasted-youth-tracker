<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** Parent decisions about Windows accounts. Unmapping an account never revokes the device. */
final class DeviceAccountHandler
{
    public function __construct(
        private readonly DeviceAccountRepositoryInterface $accounts,
        private readonly UserRepositoryInterface $users
    ) {
    }

    /** @throws InvalidArgumentException for an unknown account or child */
    public function assign(AssignDeviceAccountCommand $command): void
    {
        $account = $this->account($command->accountId);
        $userId = trim($command->userId);
        if ($userId === '' || $this->users->findById($userId) === null) {
            throw new InvalidArgumentException('Unknown child: ' . $userId);
        }
        $this->accounts->assign((int) $account->id, $userId);
    }

    /** @throws InvalidArgumentException for an unknown account */
    public function untrack(MarkDeviceAccountUntrackedCommand $command): void
    {
        $this->accounts->markUntracked((int) $this->account($command->accountId)->id);
    }

    /** @throws InvalidArgumentException for an unknown account */
    public function unassign(UnassignDeviceAccountCommand $command): void
    {
        $this->accounts->markUnassigned((int) $this->account($command->accountId)->id);
    }

    private function account(int $id): DeviceAccount
    {
        return $this->accounts->findById($id)
            ?? throw new InvalidArgumentException('Unknown Windows account: ' . $id);
    }
}
