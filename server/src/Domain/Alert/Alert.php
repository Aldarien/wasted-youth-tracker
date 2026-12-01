<?php

namespace Zieren\WYT\Domain\Alert;

/**
 * One raised condition. `conditionKey` identifies the condition instance (e.g. "this limit on this
 * day", "this device's outage that started at its last contact"): the same condition can only
 * ever raise one alert, which is what makes evaluation idempotent.
 */
final class Alert
{
    public function __construct(
        public readonly ?int $id,
        public readonly AlertType $type,
        public readonly string $conditionKey,
        public readonly string $message,
        public readonly int $createdAt,
        public readonly ?int $acknowledgedAt = null,
        public readonly ?int $emailedAt = null
    ) {
    }
}
