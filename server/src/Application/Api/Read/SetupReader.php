<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Service\SetupFacts;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /setup: how far the first-run setup of the console is, as facts. */
class SetupReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ConfigRepositoryInterface $config
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $users = $this->users->findAll();
        $first = $users[0] ?? null;

        return SetupFacts::of($users, $first === null ? [] : $this->config->findAllLimitConfigsForUsers([$first->id]));
    }
}
