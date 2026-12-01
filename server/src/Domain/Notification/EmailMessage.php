<?php

namespace Zieren\WYT\Domain\Notification;

final class EmailMessage
{
    /** @param list<string> $to */
    public function __construct(
        public readonly array $to,
        public readonly string $subject,
        public readonly string $htmlBody,
        public readonly string $textBody
    ) {
        if ($to === []) {
            throw new \InvalidArgumentException('An email needs at least one recipient.');
        }
    }
}
