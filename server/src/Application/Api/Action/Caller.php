<?php

namespace Zieren\WYT\Application\Api\Action;

use DateTimeImmutable;
use Zieren\WYT\Domain\Security\TokenLevel;

/** Who asks: the signed-in parent (may do anything) or an access token of one level. */
final class Caller
{
    private function __construct(private readonly ?TokenLevel $tokenLevel)
    {
    }

    public static function parent(): self
    {
        return new self(null);
    }

    public static function token(TokenLevel $level): self
    {
        return new self($level);
    }

    public function isToken(): bool
    {
        return $this->tokenLevel !== null;
    }

    /** @param array<string, mixed> $parsedInput */
    public function mayRun(ActionDefinition $action, array $parsedInput, DateTimeImmutable $now): bool
    {
        if ($this->tokenLevel === null) {
            return true;
        }
        if (!$this->mayEverRun($action)) {
            return false; // whatever the input, so it need not be read
        }
        $required = $action->levelFor($parsedInput, $now);
        return $required !== null && $this->tokenLevel->allows($required);
    }

    /** Whether the action is on offer to this caller for at least some input. */
    public function mayEverRun(ActionDefinition $action): bool
    {
        return $this->tokenLevel === null
            || ($action->level !== null && $this->tokenLevel->allows($action->level));
    }
}
