<?php

namespace Zieren\WYT\Application\Service\Contract;

use Psr\Http\Message\ServerRequestInterface;

/** The signed-in parent of the current web request. */
interface ParentSessionInterface
{
    /** Opens the session for this request (idempotent). */
    public function start(ServerRequestInterface $request): void;

    public function parentId(): ?int;

    /** The per-session CSRF token; created on first use and kept for the life of the session. */
    public function csrfToken(): string;

    /** Marks the session as signed in as the parent and issues a fresh session id. */
    public function login(int $parentId): void;

    /** Forgets the parent and destroys the session. */
    public function logout(): void;
}
