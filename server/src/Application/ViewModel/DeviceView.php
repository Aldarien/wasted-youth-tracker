<?php

namespace Zieren\WYT\Application\ViewModel;

use Zieren\WYT\Domain\Entity\Device;

/** One row of the devices list in the admin UI. Never carries key material. */
final class DeviceView
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        /** pending, active or revoked */
        public readonly string $status,
        public readonly ?string $childId,
        public readonly int $createdAt,
        public readonly ?int $lastSeenAt,
        /** The version the client last reported; null until it has. */
        public readonly ?string $clientVersion = null
    ) {
    }

    public static function fromDevice(Device $device): self
    {
        return new self(
            (int) $device->id,
            $device->name !== '' ? $device->name : '(unnamed)',
            $device->status(),
            $device->defaultUserId,
            $device->createdAt,
            $device->lastSeenAt,
            $device->clientVersion
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'childId' => $this->childId,
            'createdAt' => $this->createdAt,
            'lastSeenAt' => $this->lastSeenAt,
            'clientVersion' => $this->clientVersion,
        ];
    }
}
