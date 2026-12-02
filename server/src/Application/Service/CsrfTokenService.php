<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;

/** Issues and verifies the per-session CSRF token (synchronizer token pattern). */
final class CsrfTokenService
{
    public const FIELD_NAME = '_csrf';
    public const HEADER_NAME = 'X-CSRF-Token';

    public function __construct(private readonly ParentSessionInterface $session)
    {
    }

    public function token(): string
    {
        return $this->session->csrfToken();
    }

    /** Constant-time comparison; a missing, empty or non-string candidate never matches. */
    public function isValid(mixed $candidate): bool
    {
        if (!is_string($candidate) || $candidate === '') {
            return false;
        }
        return hash_equals($this->session->csrfToken(), $candidate);
    }

    /** The hidden input every POST form must include. */
    public function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD_NAME . '" value="'
            . htmlspecialchars($this->token(), ENT_QUOTES) . '">';
    }
}
