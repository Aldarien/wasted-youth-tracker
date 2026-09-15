<?php

namespace Zieren\WYT\Application\Command;

final class BlockTitleCommand implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly string $title
    ) {
    }
}
