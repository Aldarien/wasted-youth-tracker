<?php

namespace Zieren\WYT\Application\Service;

/**
 * Hands a freshly issued uninstall code from the command handler to the HTTP action that shows
 * it, without the secret passing through the (audited) command bus. Current request only;
 * `take()` clears it so it is displayed exactly once.
 */
final class IssuedUninstallCodes
{
    private ?string $code = null;
    private ?int $deviceId = null;

    public function remember(int $deviceId, string $code): void
    {
        $this->deviceId = $deviceId;
        $this->code = $code;
    }

    /** @return array{deviceId: int, code: string}|null */
    public function take(): ?array
    {
        if ($this->code === null || $this->deviceId === null) {
            return null;
        }
        $issued = ['deviceId' => $this->deviceId, 'code' => $this->code];
        $this->code = null;
        $this->deviceId = null;
        return $issued;
    }
}
