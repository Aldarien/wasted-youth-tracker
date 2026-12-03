<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Entity\Device;

/**
 * Which installer a PC may fetch and install by itself: the newest MSI in CLIENT_MSI_DIR, but only
 * after a parent approved exactly that version for that PC, and only while the PC runs an older
 * one. A newer installer arriving later needs a new approval.
 */
final class ClientUpdateService
{
    /** The first client that can update itself; older ones must be updated by hand once. */
    public const FIRST_SELF_UPDATING_VERSION = '0.1.16';

    public function __construct(private readonly ClientPackageService $packages)
    {
    }

    /** The version a parent can approve now, or null when no MSI is on offer. */
    public function availableVersion(): ?string
    {
        return $this->packages->latest(ClientPackageService::KIND_MSI)?->version;
    }

    /** `$running` is the version the PC reports with this request (null: it did not say). */
    public function approvedPackage(Device $device, ?string $running): ?ClientPackage
    {
        $approved = $device->updateVersion;
        $running ??= $device->clientVersion;
        // The cheap tests come first: this runs on every check-in.
        if ($approved === null || $running === null || version_compare($running, $approved, '>=')) {
            return null;
        }
        $package = $this->packages->latest(ClientPackageService::KIND_MSI);
        return $package !== null && $package->version === $approved ? $package : null;
    }

    public static function canSelfUpdate(?string $clientVersion): bool
    {
        return $clientVersion !== null
            && version_compare($clientVersion, self::FIRST_SELF_UPDATING_VERSION, '>=');
    }
}
