<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\UninstallCode;
use Zieren\WYT\Domain\Exception\UninstallCodeException;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface;

/**
 * Parent-only uninstall of the Windows client (docs/client-installer.md).
 *
 * A parent issues a code for one device; the device redeems it with a signed `POST /v1/uninstall`.
 * The code is 10 characters from an alphabet without look-alikes (about 50 bits), valid 30
 * minutes, single use, stored only as a hash, and burned after five wrong attempts. Redeeming
 * revokes the device.
 */
class UninstallCodeService
{
    public const TTL_SECONDS = 1800;
    public const MAX_FAILED_ATTEMPTS = 5;
    public const CODE_LENGTH = 10;
    /** No 0/O, 1/I/L: the parent reads the code aloud or types it from a screen. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const MAX_INPUT_LENGTH = 64;

    public function __construct(
        private readonly UninstallCodeRepositoryInterface $codes,
        private readonly DeviceRepositoryInterface $devices,
        private readonly TransactionManagerInterface $transactions,
        private readonly AuditLogger $audit,
        private readonly Clock $clock
    ) {
    }

    /** Returns the code as shown to the parent (`K7QM2-9XWPD`). It exists only in this value. */
    public function issue(int $deviceId): string
    {
        $raw = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $now = $this->clock->now()->getTimestamp();
        $this->codes->save(new UninstallCode($deviceId, self::hash($deviceId, $raw), $now, $now + self::TTL_SECONDS));
        return substr($raw, 0, 5) . '-' . substr($raw, 5);
    }

    /**
     * Burns the code and revokes the device when `$code` is the live code of `$deviceId`.
     * A wrong guess counts against the code even though the request ends in an error.
     *
     * @throws UninstallCodeException uninstall_code_invalid, or uninstall_code_expired for the right code too late
     */
    public function redeem(int $deviceId, string $code): void
    {
        $outcome = $this->transactions->run(function () use ($deviceId, $code): string {
            $stored = $this->codes->find($deviceId, true);
            if (
                $stored === null
                || $stored->usedAt !== null
                || $stored->failedAttempts >= self::MAX_FAILED_ATTEMPTS
            ) {
                return UninstallCodeException::INVALID;
            }
            if (!hash_equals($stored->codeHash, self::hash($deviceId, self::normalize($code)))) {
                // Committed (the closure returns instead of throwing) so guessing cannot be free.
                $this->codes->recordFailure($deviceId);
                return UninstallCodeException::INVALID;
            }
            $now = $this->clock->now()->getTimestamp();
            if ($now >= $stored->expiresAt) {
                return UninstallCodeException::EXPIRED;
            }
            $this->codes->markUsed($deviceId, $now);
            $this->devices->revoke($deviceId, $now);
            return 'ok';
        });

        if ($outcome === UninstallCodeException::INVALID) {
            throw new UninstallCodeException(UninstallCodeException::INVALID, 'Uninstall code is not valid.');
        }
        if ($outcome === UninstallCodeException::EXPIRED) {
            throw new UninstallCodeException(UninstallCodeException::EXPIRED, 'Uninstall code has expired.');
        }
        $this->audit->record(
            null,
            'DeviceUninstalled',
            'device ' . $deviceId,
            (string) json_encode(['deviceId' => $deviceId]),
            $this->clock->now()->getTimestamp()
        );
    }

    /** Upper case, without dashes and spaces: `k7qm2 9xwpd` equals `K7QM2-9XWPD`. */
    public static function normalize(string $code): string
    {
        return strtoupper(str_replace(['-', ' '], '', substr(trim($code), 0, self::MAX_INPUT_LENGTH)));
    }

    /** Salted with the device id so the same code on two devices has two hashes. */
    public static function hash(int $deviceId, string $normalizedCode): string
    {
        return hash('sha256', $deviceId . ':' . $normalizedCode);
    }
}
