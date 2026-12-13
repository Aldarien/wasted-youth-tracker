<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Event\EventDispatcher;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\Limit;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Event\UserCreated;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

class UserManagementService implements UserManagementServiceInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly LimitRepositoryInterface $limitRepository,
        private readonly TransactionManagerInterface $transactionManager,
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly EventDispatcher $eventDispatcher
    ) {
    }

    public function addUser(string $id): int
    {
        $id = $this->validName($id);
        $limitId = $this->runUniquely(function () use ($id): int {
            // The database compares names without regard to letter case (ASCII only), so does this check.
            if ($this->userRepository->findById($id) !== null) {
                throw new \InvalidArgumentException('That child already exists.');
            }
            $totalLimitName = $this->configRepository->getGlobalConfigValue(
                Defaults::TOTAL_LIMIT_NAME_CONFIG_KEY
            ) ?? Defaults::TOTAL_LIMIT_NAME;

            $this->userRepository->save(new User($id));
            $limitId = $this->limitRepository->save(
                new Limit(0, $id, $totalLimitName)
            );
            $this->userRepository->updateTotalLimit($id, $limitId);

            $this->eventDispatcher->dispatch(new UserCreated($id, $limitId));

            return $limitId;
        });
        return $limitId;
    }

    public function renameUser(string $id, string $newId): void
    {
        $newId = $this->validName($newId);
        if ($newId === $id) {
            return;
        }
        $this->runUniquely(function () use ($id, $newId): void {
            if ($this->userRepository->findById($id) === null) {
                throw new \InvalidArgumentException("Unknown child: $id");
            }
            $existing = $this->userRepository->findById($newId);
            if ($existing !== null && $existing->id !== $id) {
                throw new \InvalidArgumentException("There is already a child called {$existing->id}.");
            }
            if ($existing !== null) {
                // Only the letter case or accents change: the database sees the same name, so go through a
                // temporary one instead of adding a second row for it.
                $temporary = '~rename-' . bin2hex(random_bytes(6));
                $this->userRepository->rename($id, $temporary);
                $this->userRepository->rename($temporary, $newId);
                return;
            }
            $this->userRepository->rename($id, $newId);
        });
    }

    /**
     * The checks before a write leave a gap: two requests can both pass them. The primary key then refuses the
     * second write (error 1062) and the transaction manager rolls back and rethrows it as it came.
     */
    private function runUniquely(callable $operation): mixed
    {
        try {
            return $this->transactionManager->run($operation);
        } catch (\PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new \InvalidArgumentException('That child already exists.', 0, $exception);
            }
            throw $exception;
        }
    }

    private function validName(string $name): string
    {
        $name = trim($name);
        // users.id is VARCHAR(32) in a latin1 table on a latin1 connection: it holds 32 bytes, and UTF-8 is
        // stored as raw bytes. So the length is in bytes (an accented letter is 2, an emoji 4).
        if ($name === '' || strlen($name) > 32 || str_contains($name, '/')) {
            throw new \InvalidArgumentException(
                'A name has 1 to 32 characters and no slash. Accented letters count twice and emoji four times.'
            );
        }
        return $name;
    }

    public function removeUser(string $id): void
    {
        $this->transactionManager->run(function () use ($id): void {
            $this->userRepository->delete($id);
        });
    }

    public function ackError(string $id, string $error): void
    {
        $this->userRepository->updateAckedError($id, substr($error, 0, 15));
    }

    public function dismissError(string $id): void
    {
        $user = $this->userRepository->findById($id);
        if ($user && $user->lastError) {
            $this->ackError($id, $user->lastError);
        }
    }

    /**
     * @return User[]
     */
    public function getUsers(): array
    {
        return $this->userRepository->findAll();
    }

    public function getUnackedError(string $id): string
    {
        $user = $this->userRepository->findById($id);
        if (!$user || !$user->lastError) {
            return '';
        }
        if (substr($user->lastError, 0, 15) === $user->ackedError) {
            return '';
        }
        return $user->lastError;
    }
}
