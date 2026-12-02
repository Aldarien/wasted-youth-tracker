<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Command\LoginCommand;
use Zieren\WYT\Application\Command\LoginHandler;
use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Domain\Exception\InvalidCredentialsException;
use Zieren\WYT\Infrastructure\Security\PasswordHasher;
use Zieren\WYT\Tests\Support\ArrayParentSession;
use Zieren\WYT\Tests\Support\InMemoryParentRepository;

final class LoginHandlerTest extends TestCase
{
    private InMemoryParentRepository $parents;
    private ArrayParentSession $session;
    private PasswordHasher $hasher;
    private LoginHandler $handler;
    private int $parentId;

    protected function setUp(): void
    {
        $this->hasher = new PasswordHasher(['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $this->parents = new InMemoryParentRepository();
        $this->session = new ArrayParentSession();
        $this->handler = new LoginHandler($this->parents, $this->hasher, $this->session);
        $this->parentId = (int) $this->parents->add(
            new ParentUser(null, 'mum', $this->hasher->hash('s3cret-pass'), 1)
        )->id;
    }

    public function testValidCredentialsSignInAndRegenerateSession(): void
    {
        ($this->handler)(new LoginCommand('mum', 's3cret-pass'));

        $this->assertSame($this->parentId, $this->session->parentId());
        $this->assertSame(1, $this->session->regenerations);
    }

    public function testUsernameIsCaseInsensitiveAndTrimmed(): void
    {
        ($this->handler)(new LoginCommand('  MUM ', 's3cret-pass'));

        $this->assertSame($this->parentId, $this->session->parentId());
    }

    public function testWrongPasswordAndUnknownUserFailIdentically(): void
    {
        $messages = [];
        foreach ([['mum', 'nope'], ['nobody', 's3cret-pass']] as [$user, $pass]) {
            try {
                ($this->handler)(new LoginCommand($user, $pass));
                $this->fail('Expected InvalidCredentialsException');
            } catch (InvalidCredentialsException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame($messages[0], $messages[1]);
        $this->assertNull($this->session->parentId());
        $this->assertSame(0, $this->session->regenerations);
    }

    public function testOutdatedHashIsUpgradedOnLogin(): void
    {
        $weak = new PasswordHasher(['memory_cost' => 512, 'time_cost' => 1, 'threads' => 1]);
        $parents = new InMemoryParentRepository();
        $saved = $parents->add(new ParentUser(null, 'dad', $weak->hash('pw-12345678'), 1));
        $handler = new LoginHandler($parents, $this->hasher, $this->session);

        $handler(new LoginCommand('dad', 'pw-12345678'));

        $this->assertNotSame($saved->passwordHash, $parents->findByUsername('dad')?->passwordHash);
        $this->assertFalse($this->hasher->needsRehash((string) $parents->findByUsername('dad')?->passwordHash));
    }
}
