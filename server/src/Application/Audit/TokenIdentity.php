<?php

namespace Zieren\WYT\Application\Audit;

use Zieren\WYT\Domain\Entity\ParentToken;

/** The access token the current request authenticated with, if any. One shared instance per request. */
final class TokenIdentity
{
    private ?ParentToken $token = null;

    public function set(ParentToken $token): void
    {
        $this->token = $token;
    }

    public function get(): ?ParentToken
    {
        return $this->token;
    }
}
