<?php

namespace Zieren\WYT\Domain\Repository;

use DateTimeImmutable;

/** The window titles seen lately. */
interface WindowTitleSearchRepositoryInterface
{
    /** @return list<string> distinct titles of all children since $from, the latest first */
    public function titlesSince(DateTimeImmutable $from): array;
}
