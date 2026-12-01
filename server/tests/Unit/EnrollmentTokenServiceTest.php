<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\EnrollmentTokenService;
use Zieren\WYT\Domain\Exception\EnrollmentTokenException;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\InMemoryEnrollmentTokenRepository;

final class EnrollmentTokenServiceTest extends TestCase
{
    private const NOW = 1767225600;

    private InMemoryEnrollmentTokenRepository $repository;
    private FrozenClock $clock;
    private EnrollmentTokenService $service;

    protected function setUp(): void
    {
        $this->repository = new InMemoryEnrollmentTokenRepository();
        $this->clock = new FrozenClock((new DateTimeImmutable())->setTimestamp(self::NOW));
        $this->service = new EnrollmentTokenService($this->repository, $this->clock);
    }

    public function testIssuedTokenIs32RandomBytesAndOnlyItsHashIsStored(): void
    {
        $token = $this->service->issue(7);

        $this->assertSame(32, strlen((string) Base64Url::decode($token)));
        $this->assertNotSame($token, $this->service->issue(7));
        $hash = hash('sha256', $token);
        $this->assertArrayHasKey($hash, $this->repository->tokens);
        $this->assertArrayNotHasKey($token, $this->repository->tokens);
        foreach ($this->repository->tokens as $stored) {
            $this->assertStringNotContainsString($token, serialize($stored));
        }
        $stored = $this->repository->tokens[$hash];
        $this->assertSame(7, $stored->deviceId);
        $this->assertSame(self::NOW, $stored->createdAt);
        $this->assertSame(self::NOW + 86400, $stored->expiresAt);
        $this->assertNull($stored->usedAt);
    }

    public function testRedeemReturnsTheDeviceAndBurnsTheToken(): void
    {
        $token = $this->service->issue(7);

        $this->assertSame(7, $this->service->redeem($token));
        $this->assertSame(self::NOW, $this->repository->tokens[hash('sha256', $token)]->usedAt);
    }

    public function testReuseIsRejectedAsInvalid(): void
    {
        $token = $this->service->issue(7);
        $this->service->redeem($token);

        $this->assertRejected(EnrollmentTokenException::INVALID, $token);
    }

    public function testUnknownAndEmptyTokensAreInvalid(): void
    {
        $this->assertRejected(EnrollmentTokenException::INVALID, 'nope');
        $this->assertRejected(EnrollmentTokenException::INVALID, '');
        $this->assertRejected(EnrollmentTokenException::INVALID, str_repeat('a', 500));
    }

    public function testTokenIsValidUpToTheExpiryInstant(): void
    {
        $token = $this->service->issue(7);
        $this->clock->advance(86400 - 1);

        $this->assertSame(7, $this->service->redeem($token));
    }

    public function testExpiredTokenIsRejectedAndNotBurned(): void
    {
        $token = $this->service->issue(7);
        $this->clock->advance(86400);

        $this->assertRejected(EnrollmentTokenException::EXPIRED, $token);
        $this->assertNull($this->repository->tokens[hash('sha256', $token)]->usedAt);
    }

    private function assertRejected(string $code, string $token): void
    {
        try {
            $this->service->redeem($token);
            $this->fail('Expected EnrollmentTokenException');
        } catch (EnrollmentTokenException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
