<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Infrastructure\Persistence\PdoParentRepository;

final class FirstRunSetupTest extends WebTestCase
{
    private const GOOD = [
        'username' => 'mum',
        'password' => 'a-long-enough-pass',
        'passwordConfirm' => 'a-long-enough-pass',
    ];

    public function testLoginRedirectsToSetupWhileNoParentExists(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/login');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/setup', $response->getHeaderLine('Location'));
    }

    public function testSetupFormRendersWhenEmpty(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'GET', '/setup');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('name="passwordConfirm"', (string) $response->getBody());
    }

    public function testSetupCreatesParentAndSignsIn(): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'POST', '/setup', self::GOOD);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $repository = new PdoParentRepository($this->connection);
        $parent = $repository->findByUsername('mum');
        $this->assertNotNull($parent);
        $this->assertStringStartsWith('$argon2id$', $parent->passwordHash);
        $this->assertSame($parent->id, $this->session->parentId());
    }

    public function testSetupDisablesItselfOnceAParentExists(): void
    {
        $this->createParent('existing');
        $app = $this->buildApp();

        $get = $this->request($app, 'GET', '/setup');
        $post = $this->request($app, 'POST', '/setup', self::GOOD);

        $this->assertSame(404, $get->getStatusCode());
        $this->assertSame(404, $post->getStatusCode());
        $this->assertSame(1, (new PdoParentRepository($this->connection))->count());
        $this->assertNull($this->session->parentId());
    }

    public function testSecondSetupAfterFirstIsRefused(): void
    {
        $app = $this->buildApp();
        $this->request($app, 'POST', '/setup', self::GOOD);

        $second = $this->request($app, 'POST', '/setup', ['username' => 'eve'] + self::GOOD);

        $this->assertSame(404, $second->getStatusCode());
        $this->assertNull((new PdoParentRepository($this->connection))->findByUsername('eve'));
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function invalidForms(): array
    {
        return [
            'short password' => [['password' => 'short', 'passwordConfirm' => 'short'] + self::GOOD, 'between 12'],
            'mismatch' => [['passwordConfirm' => 'something-else-entirely'] + self::GOOD, 'do not match'],
            'bad username' => [['username' => 'a b'] + self::GOOD, 'Username must be'],
            'empty username' => [['username' => ''] + self::GOOD, 'Username must be'],
        ];
    }

    /** @param array<string, string> $form */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidForms')]
    public function testInvalidInputIsRejectedWithMessage(array $form, string $message): void
    {
        $app = $this->buildApp();

        $response = $this->request($app, 'POST', '/setup', $form);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString($message, (string) $response->getBody());
        $this->assertSame(0, (new PdoParentRepository($this->connection))->count());
    }
}
