<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\InMemoryParentTokenRepository;

final class ParentTokenServiceTest extends TestCase
{
    private InMemoryParentTokenRepository $tokens;
    private FrozenClock $clock;
    private ParentTokenService $service;

    protected function setUp(): void
    {
        $this->tokens = new InMemoryParentTokenRepository();
        $this->clock = new FrozenClock(new DateTimeImmutable('@1000'));
        $this->service = new ParentTokenService($this->tokens, $this->clock);
    }

    public function testIssuesAPrefixedSecretAndStoresOnlyItsHash(): void
    {
        $secret = $this->service->issue(7, '  laptop ', TokenLevel::Read, 90);

        $this->assertStringStartsWith('wyt_pat_', $secret);
        $this->assertSame(strlen('wyt_pat_') + 43, strlen($secret));
        $stored = $this->tokens->all()[0];
        $this->assertSame(hash('sha256', $secret), $stored->tokenHash);
        $this->assertSame('laptop', $stored->name);
        $this->assertSame(1000 + 90 * 86400, $stored->expiresAt);
    }

    public function testAuthenticateReturnsTheTokenAndRecordsTheUse(): void
    {
        $secret = $this->issue();
        $this->clock->advance(50);

        $token = $this->service->authenticate($secret);

        $this->assertNotNull($token);
        $this->assertSame(7, $token->parentId);
        $this->assertSame(TokenLevel::Daily, $token->level);
        $this->assertSame(1050, $this->tokens->all()[0]->lastUsedAt);
    }

    public function testAuthenticateRejectsAnythingButTheExactSecret(): void
    {
        $secret = $this->issue();
        $changed = substr($secret, 0, -1) . (str_ends_with($secret, 'A') ? 'B' : 'A');

        $this->assertNull($this->service->authenticate(''));
        $this->assertNull($this->service->authenticate(substr($secret, strlen('wyt_pat_'))));
        $this->assertNull($this->service->authenticate($changed));
        $this->assertNull($this->service->authenticate(str_repeat('x', 5000)));
        $this->assertNull($this->tokens->all()[0]->lastUsedAt);
    }

    public function testARevokedTokenNoLongerAuthenticates(): void
    {
        $secret = $this->issue();

        $this->service->revoke((int) $this->tokens->all()[0]->id);

        $this->assertNull($this->service->authenticate($secret));
        $this->assertSame(1000, $this->tokens->all()[0]->revokedAt);
    }

    public function testTheSecretWorksUpToTheExpiryInstant(): void
    {
        $secret = $this->issue();
        $this->clock->advance(30 * 86400 - 1);

        $this->assertNotNull($this->service->authenticate($secret));

        $this->clock->advance(1);

        $this->assertNull($this->service->authenticate($secret));
    }

    public function testListsAllTokensNewestFirst(): void
    {
        $this->service->issue(7, 'laptop', TokenLevel::Read, 30);
        $this->service->issue(8, 'phone', TokenLevel::Manage, 365);

        $names = array_map(static fn ($token) => $token->name, $this->service->all());

        $this->assertSame(['phone', 'laptop'], $names);
    }

    #[DataProvider('invalidRequests')]
    public function testRefusesAnInvalidRequestAndStoresNothing(string $name, int $days, string $message): void
    {
        try {
            $this->service->issue(7, $name, TokenLevel::Read, $days);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame([], $this->tokens->all());
    }

    /** @return array<string, array{string, int, string}> */
    public static function invalidRequests(): array
    {
        return [
            'blank name' => ['   ', 90, 'Give the token a name.'],
            '66 byte name' => [str_repeat('á', 33), 90, 'Use a shorter name.'],
            'zero days' => ['laptop', 0, 'Choose 30, 90 or 365 days.'],
            '91 days' => ['laptop', 91, 'Choose 30, 90 or 365 days.'],
            '100000 days' => ['laptop', 100000, 'Choose 30, 90 or 365 days.'],
        ];
    }

    public function testAcceptsA64ByteName(): void
    {
        $this->service->issue(7, str_repeat('á', 32), TokenLevel::Read, 90);

        $this->assertSame(str_repeat('á', 32), $this->tokens->all()[0]->name);
    }

    private function issue(): string
    {
        return $this->service->issue(7, 'laptop', TokenLevel::Daily, 30);
    }
}
