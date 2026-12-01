<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\DeviceAccount;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/**
 * Resolves (authenticated device, reported SID) to the account row that decides which child, if any,
 * a /v1 request belongs to (docs/api/v1.md section 2). The request never names a child.
 */
class DeviceAccountService
{
    public function __construct(
        private readonly DeviceAccountRepositoryInterface $accounts,
        private readonly DeviceRepositoryInterface $devices,
        private readonly Clock $clock
    ) {
    }

    /**
     * Finds or creates the account row and keeps `last_seen_at` and the display name fresh.
     *
     * An unknown SID becomes an `unassigned` row, with one exception that replaces the interim
     * "default child" rule: a device that was added with a child and has no account yet maps the
     * first SID it reports to that child (tracked) and drops the device-level default. Every
     * later SID on that device starts unassigned. A blank `$windowsName` (GET /v1/config only
     * knows the SID) never erases a known name.
     */
    public function resolve(Device $device, string $windowsSid, string $windowsName): DeviceAccount
    {
        if ($device->id === null) {
            throw new \LogicException('Only stored devices can report accounts.');
        }
        $now = $this->clock->now()->getTimestamp();

        if (
            $device->defaultUserId !== null
            && $this->accounts->findByDeviceAndSid($device->id, $windowsSid) === null
            && $this->accounts->findByDevice($device->id) === []
        ) {
            $account = $this->accounts->createTracked(
                $device->id,
                $windowsSid,
                $windowsName,
                $device->defaultUserId,
                $now
            );
            $this->devices->clearDefaultUser($device->id);
            return $account;
        }

        return $this->accounts->recordSighting($device->id, $windowsSid, $windowsName, $now);
    }
}
