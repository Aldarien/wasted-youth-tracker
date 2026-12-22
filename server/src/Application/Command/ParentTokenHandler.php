<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\IssuedParentTokens;
use Zieren\WYT\Application\Service\ParentTokenService;

final class ParentTokenHandler
{
    public function __construct(
        private readonly ParentTokenService $tokens,
        private readonly IssuedParentTokens $issued
    ) {
    }

    /** @throws InvalidArgumentException with a user-presentable message for invalid input */
    public function create(CreateParentTokenCommand $command): void
    {
        $this->issued->remember(
            $this->tokens->issue($command->parentId, $command->name, $command->level, $command->days)
        );
    }

    public function revoke(RevokeParentTokenCommand $command): void
    {
        $this->tokens->revoke($command->id);
    }
}
