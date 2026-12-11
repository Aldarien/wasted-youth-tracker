<?php

namespace Zieren\WYT\Application\Api;

use Zieren\WYT\Application\Api\Read\ChildReader;
use Zieren\WYT\Application\Api\Read\OverviewReader;

/** The parent API answered from this server's own data. */
final class LocalParentApi implements ParentApi
{
    public function __construct(
        private readonly OverviewReader $overview,
        private readonly ChildReader $children
    ) {
    }

    public function overview(): array
    {
        return $this->overview->read();
    }

    public function child(string $id, int $historyPage): ?array
    {
        return $this->children->read($id, $historyPage);
    }
}
