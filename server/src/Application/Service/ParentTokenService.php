<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Repository\ParentTokenRepositoryInterface;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Domain\Security\TokenLevel;

/**
 * Issues, checks and revokes parent access tokens for the API.
 *
 * The secret is a fixed prefix plus 32 random bytes, base64url encoded. Only its SHA-256 hash
 * is stored, so a database leak does not give access.
 */
class ParentTokenService
{
    public const PREFIX = 'wyt_pat_';
    public const DAYS = [30, 90, 365];
    public const DEFAULT_DAYS = 90;
    public const MAX_NAME_BYTES = 64;
    private const TOKEN_BYTES = 32;
    private const MAX_SECRET_LENGTH = 128;

    public function __construct(
        private readonly ParentTokenRepositoryInterface $tokens,
        private readonly Clock $clock
    ) {
    }

    /**
     * Returns the secret. It exists only in this return value; show it once and drop it.
     *
     * @throws InvalidArgumentException when the name or the lifetime is not acceptable
     */
    public function issue(int $parentId, string $name, TokenLevel $level, int $days): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Give the token a name.');
        }
        if (strlen($name) > self::MAX_NAME_BYTES) {
            throw new InvalidArgumentException('Use a shorter name.');
        }
        if (!in_array($days, self::DAYS, true)) {
            throw new InvalidArgumentException('Choose 30, 90 or 365 days.');
        }
        $secret = self::PREFIX . Base64Url::encode(random_bytes(self::TOKEN_BYTES));
        $now = $this->clock->now()->getTimestamp();
        $this->tokens->add(new ParentToken(
            null,
            $parentId,
            $name,
            $level,
            self::hash($secret),
            $now,
            $now + $days * 86400
        ));
        return $secret;
    }

    /** Returns the usable token for this secret and records the use, or null. */
    public function authenticate(string $secret): ?ParentToken
    {
        if (strlen($secret) > self::MAX_SECRET_LENGTH || !str_starts_with($secret, self::PREFIX)) {
            return null;
        }
        $token = $this->tokens->findByHash(self::hash($secret));
        $now = $this->clock->now()->getTimestamp();
        if ($token === null || !$token->isUsable($now)) {
            return null;
        }
        $this->tokens->touch((int) $token->id, $now);
        return $token;
    }

    /** @return list<ParentToken> newest first */
    public function all(): array
    {
        return $this->tokens->all();
    }

    public function revoke(int $id): void
    {
        $this->tokens->revoke($id, $this->clock->now()->getTimestamp());
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
