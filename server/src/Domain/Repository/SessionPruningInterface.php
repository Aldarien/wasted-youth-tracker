<?php

namespace Zieren\WYT\Domain\Repository;

interface SessionPruningInterface
{
    /** Deletes sessions past their expiry and returns how many were removed. */
    public function deleteExpired(): int;
}
