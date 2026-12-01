<?php

namespace Zieren\WYT\Application\Command;

/**
 * Registers a pending device and issues its one-time enrollment token. The token is not part of
 * the command (commands may be logged): the handler leaves it in IssuedEnrollmentTokens.
 */
final class AddDeviceCommand implements Command
{
    public function __construct(
        public readonly string $name,
        /** Interim child for this device's activity until account mapping (P1-6) exists. */
        public readonly ?string $defaultUserId = null
    ) {
    }
}
