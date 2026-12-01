<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Domain\Exception\SetupAlreadyCompletedException;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;
use Zieren\WYT\Domain\Security\PasswordHasherInterface;

/** One-time bootstrap of the first parent account; refuses once any parent exists. */
final class CreateFirstParentHandler
{
    public const MIN_PASSWORD_LENGTH = 12;
    public const MAX_PASSWORD_LENGTH = 256;

    public function __construct(
        private readonly ParentRepositoryInterface $parents,
        private readonly PasswordHasherInterface $hasher,
        private readonly ParentSessionInterface $session,
        private readonly Clock $clock
    ) {
    }

    /**
     * @throws SetupAlreadyCompletedException when a parent already exists
     * @throws InvalidArgumentException with a user-presentable message for invalid input
     */
    public function __invoke(CreateFirstParentCommand $command): void
    {
        if ($this->parents->count() > 0) {
            throw new SetupAlreadyCompletedException('A parent account already exists.');
        }
        $username = trim($command->username);
        if (preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username) !== 1) {
            throw new InvalidArgumentException(
                'Username must be 3 to 64 characters: letters, digits, dot, dash or underscore.'
            );
        }
        $length = strlen($command->password);
        if ($length < self::MIN_PASSWORD_LENGTH || $length > self::MAX_PASSWORD_LENGTH) {
            throw new InvalidArgumentException(
                'Password must be between ' . self::MIN_PASSWORD_LENGTH . ' and '
                . self::MAX_PASSWORD_LENGTH . ' characters.'
            );
        }

        $parent = $this->parents->add(new ParentUser(
            null,
            $username,
            $this->hasher->hash($command->password),
            $this->clock->now()->getTimestamp()
        ));
        if ($parent->id !== null) {
            $this->session->login($parent->id);
        }
    }
}
