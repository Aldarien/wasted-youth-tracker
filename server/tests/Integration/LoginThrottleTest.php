<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Infrastructure\Persistence\PdoLoginAttemptRepository;

final class LoginThrottleTest extends WebTestCase
{
    public function testRepositoryCountsClearsAndPurges(): void
    {
        $repo = new PdoLoginAttemptRepository($this->connection);
        $repo->recordFailure('mum', '1.1.1.1', 100);
        $repo->recordFailure('mum', '1.1.1.1', 200);
        $repo->recordFailure('mum', '2.2.2.2', 200);

        $this->assertSame(2, $repo->countFailuresSince('mum', '1.1.1.1', 0));
        $this->assertSame(1, $repo->countFailuresSince('mum', '1.1.1.1', 100));

        $repo->purgeBefore(100);
        $this->assertSame(1, $repo->countFailuresSince('mum', '1.1.1.1', 0));

        $repo->clear('mum', '1.1.1.1');
        $this->assertSame(0, $repo->countFailuresSince('mum', '1.1.1.1', 0));
        $this->assertSame(1, $repo->countFailuresSince('mum', '2.2.2.2', 0));
    }

    public function testLoginIsLockedAfterRepeatedFailuresEvenWithTheRightPassword(): void
    {
        $this->createParent();
        $app = $this->buildApp();

        for ($i = 0; $i < 5; $i++) {
            $failed = $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'wrong']);
            $this->assertSame(401, $failed->getStatusCode());
        }
        $locked = $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'correct-horse-battery']);

        $this->assertSame(429, $locked->getStatusCode());
        $this->assertStringContainsString('Too many failed attempts', (string) $locked->getBody());
        $this->assertNull($this->session->parentId());
    }

    public function testUnknownUsernamesAreLockedToo(): void
    {
        $this->createParent();
        $app = $this->buildApp();

        for ($i = 0; $i < 5; $i++) {
            $this->request($app, 'POST', '/login', ['username' => 'ghost', 'password' => 'wrong']);
        }
        $response = $this->request($app, 'POST', '/login', ['username' => 'ghost', 'password' => 'wrong']);

        $this->assertSame(429, $response->getStatusCode());
    }

    public function testOtherUsernamesAreNotAffected(): void
    {
        $this->createParent();
        $app = $this->buildApp();
        for ($i = 0; $i < 5; $i++) {
            $this->request($app, 'POST', '/login', ['username' => 'ghost', 'password' => 'wrong']);
        }

        $response = $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'correct-horse-battery']);

        $this->assertSame(303, $response->getStatusCode());
    }

    public function testSuccessfulLoginResetsTheCounter(): void
    {
        $this->createParent();
        $app = $this->buildApp();
        for ($i = 0; $i < 4; $i++) {
            $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'wrong']);
        }
        $this->request($app, 'POST', '/login', ['username' => 'mum', 'password' => 'correct-horse-battery']);

        $this->assertSame([], $this->connection->query('SELECT id FROM login_attempts'));
    }
}
