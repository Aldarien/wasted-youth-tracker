<?php

namespace Zieren\WYT\Application\Service;

/**
 * Hands a freshly issued access token secret from the command handler to the HTTP action that
 * shows it, without the secret passing through the command bus. Holds it in memory for the
 * current request only; `take()` clears it, so it can be displayed exactly once.
 */
final class IssuedParentTokens
{
    private ?string $secret = null;

    public function remember(string $secret): void
    {
        $this->secret = $secret;
    }

    public function take(): ?string
    {
        $secret = $this->secret;
        $this->secret = null;
        return $secret;
    }
}
