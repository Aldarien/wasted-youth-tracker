<?php

namespace Zieren\WYT\Application\Command;

final class LoginCommand implements Command
{
    public function __construct(
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password
    ) {
    }
}
