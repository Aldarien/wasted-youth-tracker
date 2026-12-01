<?php

namespace Zieren\WYT\Application\ViewModel;

use Zieren\WYT\Domain\Entity\DeviceAccount;

/** One Windows account row in the admin UI. */
final class DeviceAccountView
{
    public function __construct(
        public readonly int $id,
        public readonly int $deviceId,
        public readonly string $sid,
        public readonly string $name,
        /** tracked, untracked or unassigned (a tracked account whose child was removed counts as unassigned) */
        public readonly string $mode,
        public readonly ?string $childId,
        public readonly int $firstSeenAt,
        public readonly int $lastSeenAt
    ) {
    }

    public static function fromAccount(DeviceAccount $account): self
    {
        return new self(
            (int) $account->id,
            $account->deviceId,
            $account->windowsSid,
            $account->windowsName !== '' ? $account->windowsName : '(name not reported yet)',
            $account->effectiveMode(),
            $account->userId,
            $account->firstSeenAt,
            $account->lastSeenAt
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'deviceId' => $this->deviceId,
            'sid' => $this->sid,
            'name' => $this->name,
            'mode' => $this->mode,
            'childId' => $this->childId,
            'firstSeenAt' => $this->firstSeenAt,
            'lastSeenAt' => $this->lastSeenAt,
        ];
    }
}
