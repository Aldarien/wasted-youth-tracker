<?php

namespace Zieren\WYT\Domain\Notification;

final class PushMessage
{
    /** @param list<string> $tags ntfy emoji short codes / plain tags */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly int $priority = 3,
        public readonly array $tags = []
    ) {
        if ($priority < 1 || $priority > 5) {
            throw new \InvalidArgumentException('Push priority must be 1-5.');
        }
    }
}
