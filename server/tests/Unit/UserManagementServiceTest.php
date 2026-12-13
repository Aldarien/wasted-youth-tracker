<?php

namespace Zieren\WYT\Tests\Unit;

use PDOException;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Event\EventDispatcher;
use Zieren\WYT\Application\Service\UserManagementService;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

class UserManagementServiceTest extends TestCase
{
    private function service(UserRepositoryInterface $users): UserManagementService
    {
        $transactions = $this->createStub(TransactionManagerInterface::class);
        $transactions->method('run')->willReturnCallback(fn(callable $operation) => $operation());
        return new UserManagementService(
            $users,
            $this->createStub(LimitRepositoryInterface::class),
            $transactions,
            $this->createStub(ConfigRepositoryInterface::class),
            $this->createStub(EventDispatcher::class)
        );
    }

    private function pdoError(int $code): PDOException
    {
        $exception = new PDOException('database error');
        $exception->errorInfo = ['23000', $code, 'database error'];
        return $exception;
    }

    public function testASimultaneousAddOfTheSameNameIsTheDuplicateMessage(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('save')->willThrowException($this->pdoError(1062));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That child already exists.');
        $this->service($users)->addUser('ana');
    }

    public function testAnotherDatabaseErrorOnAddPropagates(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('save')->willThrowException($this->pdoError(1213));

        $this->expectException(PDOException::class);
        $this->service($users)->addUser('ana');
    }

    public function testASimultaneousRenameToTheSameNameIsTheDuplicateMessage(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(
            fn(string $id) => $id === 'ana' ? new User('ana') : null
        );
        $users->method('rename')->willThrowException($this->pdoError(1062));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That child already exists.');
        $this->service($users)->renameUser('ana', 'bea');
    }

    public function testAnotherDatabaseErrorOnRenamePropagates(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(
            fn(string $id) => $id === 'ana' ? new User('ana') : null
        );
        $users->method('rename')->willThrowException($this->pdoError(1213));

        $this->expectException(PDOException::class);
        $this->service($users)->renameUser('ana', 'bea');
    }

    public function testNamesAreMeasuredInBytes(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturn(null);
        $saved = [];
        $users->method('save')->willReturnCallback(function (User $user) use (&$saved): void {
            $saved[] = $user->id;
        });
        $service = $this->service($users);

        $service->addUser(str_repeat('é', 16));
        $this->assertSame([str_repeat('é', 16)], $saved);

        foreach ([str_repeat('é', 17), str_repeat('😀', 9)] as $name) {
            try {
                $service->addUser($name);
                $this->fail('A name over 32 bytes must be refused.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('A name has 1 to 32', $exception->getMessage());
            }
        }
        $this->assertCount(1, $saved);
    }
}
