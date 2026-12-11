<?php

namespace Zieren\WYT\Domain\Security;

/** What a parent access token may do. Each level includes the ones before it. */
enum TokenLevel: string
{
    case Read = 'read';
    case Daily = 'daily';
    case Manage = 'manage';

    public function allows(TokenLevel $required): bool
    {
        return $this->rank() >= $required->rank();
    }

    private function rank(): int
    {
        return match ($this) {
            self::Read => 1,
            self::Daily => 2,
            self::Manage => 3,
        };
    }
}
