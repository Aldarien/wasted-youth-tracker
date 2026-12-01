<?php

namespace Zieren\WYT\Application\Service;

/**
 * Hands a freshly issued enrollment secret from the command handler to the HTTP action that
 * shows it, without the secret passing through the command bus. Holds it in memory for the
 * current request only; `take()` clears it, so it can be displayed exactly once.
 */
final class IssuedEnrollmentTokens
{
    private ?string $token = null;
    private ?int $deviceId = null;

    public function remember(int $deviceId, string $token): void
    {
        $this->deviceId = $deviceId;
        $this->token = $token;
    }

    /** @return array{deviceId: int, token: string}|null */
    public function take(): ?array
    {
        if ($this->token === null || $this->deviceId === null) {
            return null;
        }
        $issued = ['deviceId' => $this->deviceId, 'token' => $this->token];
        $this->token = null;
        $this->deviceId = null;
        return $issued;
    }
}
