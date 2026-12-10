<?php

namespace Zieren\WYT\Domain\Entity;

use Zieren\WYT\Domain\ValueObject\WindowSource;

final class ActivityRecord
{
    public function __construct(
        public readonly string $userId,
        public readonly int $seq,
        public readonly int $fromTs,
        public readonly int $toTs,
        public readonly int $classId,
        public readonly string $title,
        public readonly ?string $hostname = null,
        public readonly ?int $deviceId = null,
        public readonly ?WindowSource $source = null
    ) {
    }
}
