<?php

namespace Zieren\WYT\Tests\Support;

use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;

/** In-memory session for tests; counts id regenerations to check fixation defence. */
final class ArrayParentSession implements ParentSessionInterface
{
    public int $regenerations = 0;
    public bool $started = false;
    private ?int $parentId = null;
    private ?string $csrf = null;

    public function start(ServerRequestInterface $request): void
    {
        $this->started = true;
    }

    public function parentId(): ?int
    {
        return $this->parentId;
    }

    public function csrfToken(): string
    {
        return $this->csrf ??= bin2hex(random_bytes(16));
    }

    public function login(int $parentId): void
    {
        $this->regenerations++;
        $this->parentId = $parentId;
    }

    public function logout(): void
    {
        $this->parentId = null;
    }
}
