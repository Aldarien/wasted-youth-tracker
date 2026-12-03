<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Entity\Device;

interface DeviceRepositoryInterface
{
    /** Inserts a device (normally pending: no key yet) and returns it with its id. */
    public function add(Device $device): Device;

    public function findById(int $id): ?Device;

    public function findByPublicKey(string $publicKey): ?Device;

    /**
     * All devices, newest first.
     *
     * @return list<Device>
     */
    public function all(): array;

    /**
     * Stores the key on a pending device. A blank current name is replaced by `$reportedName`.
     *
     * @throws \Zieren\WYT\Domain\Exception\DeviceKeyAlreadyEnrolledException when another device has the key
     */
    public function enroll(int $id, string $publicKey, ?string $reportedName, int $now): void;

    /** Records the last-seen time and, when given, the version the client reported. */
    public function touch(int $id, int $now, ?string $clientVersion = null): void;

    /** The client version this PC may install by itself. */
    public function approveUpdate(int $id, string $version): void;

    /** Drops the legacy device-level default child (consumed when the first account is mapped). */
    public function clearDefaultUser(int $id): void;

    /** Idempotent: an already revoked device keeps its original revocation time. */
    public function revoke(int $id, int $now): void;
}
