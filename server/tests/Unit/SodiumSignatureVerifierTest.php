<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Domain\Security\SignedRequest;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Security\SodiumSignatureVerifier;

final class SodiumSignatureVerifierTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $fixture;
    private string $publicKey;
    private FrozenClock $clock;
    private SodiumSignatureVerifier $verifier;

    protected function setUp(): void
    {
        // server/ is mounted at /app in the gate, so docs/ is not reachable there; the fixture
        // lives in the repo root docs and is read from either layout.
        $candidates = [
            dirname(__DIR__, 3) . '/docs/api/fixtures/signature-vectors.json',
            dirname(__DIR__, 2) . '/docs/api/fixtures/signature-vectors.json',
        ];
        $json = false;
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $json = file_get_contents($path);
                break;
            }
        }
        $this->assertNotFalse($json, 'signature-vectors.json not found');
        $this->fixture = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->publicKey = (string)Base64Url::decode($this->fixture['keypair']['public_key']);
        $this->clock = new FrozenClock((new DateTimeImmutable())->setTimestamp($this->fixture['now']));
        $this->verifier = new SodiumSignatureVerifier($this->clock);
    }

    /** @return array<string, array{0: int}> */
    public static function vectorIndexes(): array
    {
        return ['rx post' => [0], 'config get with query' => [1], 'utf8 body' => [2]];
    }

    /** @return array<string, string> */
    private function vector(int $i): array
    {
        return $this->fixture['vectors'][$i];
    }

    /** @param array<string, string> $v */
    private function requestFor(array $v, ?string $body = null, ?string $target = null): SignedRequest
    {
        return SignedRequest::fromHeaders(
            $v['method'],
            $target ?? $v['path'],
            $body ?? $v['body'],
            $v['timestamp'],
            $v['nonce'],
            $v['signature']
        );
    }

    #[DataProvider('vectorIndexes')]
    public function testCanonicalStringMatchesFixture(int $i): void
    {
        $v = $this->vector($i);
        $this->assertSame($v['body_sha256'], hash('sha256', $v['body']));
        $this->assertSame($v['canonical_string'], $this->requestFor($v)->canonical());
    }

    #[DataProvider('vectorIndexes')]
    public function testValidVectorVerifies(int $i): void
    {
        $this->verifier->verify($this->requestFor($this->vector($i)), $this->publicKey);
        $this->addToAssertionCount(1);
    }

    public function testSignatureProducedHereMatchesFixture(): void
    {
        $secret = (string)Base64Url::decode($this->fixture['keypair']['secret_key']);
        $v = $this->vector(0);
        $signature = Base64Url::encode(sodium_crypto_sign_detached($v['canonical_string'], $secret));
        $this->assertSame($v['signature'], $signature);
    }

    public function testTamperedBodyIsRejected(): void
    {
        $v = $this->vector(0);
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify($this->requestFor($v, $v['body'] . ' '), $this->publicKey)
        );
    }

    public function testTamperedPathAndMethodAreRejected(): void
    {
        $v = $this->vector(1);
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify(
                $this->requestFor($v, null, '/v1/config?sid=S-1-5-21-1-2-3-1002'),
                $this->publicKey
            )
        );
        $post = SignedRequest::fromHeaders('POST', $v['path'], $v['body'], $v['timestamp'], $v['nonce'], $v['signature']);
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify($post, $this->publicKey)
        );
    }

    public function testTamperedTimestampOrNonceIsRejected(): void
    {
        $v = $this->vector(0);
        $newTs = SignedRequest::fromHeaders(
            $v['method'],
            $v['path'],
            $v['body'],
            (string)((int)$v['timestamp'] + 1),
            $v['nonce'],
            $v['signature']
        );
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify($newTs, $this->publicKey)
        );
        $newNonce = SignedRequest::fromHeaders(
            $v['method'],
            $v['path'],
            $v['body'],
            $v['timestamp'],
            Base64Url::encode(str_repeat('z', 16)),
            $v['signature']
        );
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify($newNonce, $this->publicKey)
        );
    }

    public function testWrongKeyIsRejected(): void
    {
        $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $this->assertFailsWith(
            SignatureException::BAD_SIGNATURE,
            fn () => $this->verifier->verify($this->requestFor($this->vector(0)), $other)
        );
    }

    public function testExpiredTimestampBoundaryIsInclusiveAt300Seconds(): void
    {
        $v = $this->vector(0);
        $this->clock->advance(300);
        $this->verifier->verify($this->requestFor($v), $this->publicKey);

        $this->clock->advance(1);
        try {
            $this->verifier->verify($this->requestFor($v), $this->publicKey);
            $this->fail('Expected timestamp_out_of_window');
        } catch (SignatureException $e) {
            $this->assertSame(SignatureException::TIMESTAMP_OUT_OF_WINDOW, $e->errorCode);
            $this->assertSame($this->fixture['now'] + 301, $e->serverTime);
        }
    }

    public function testFutureTimestampBeyondWindowIsRejected(): void
    {
        $this->clock->advance(-301);
        $this->assertFailsWith(
            SignatureException::TIMESTAMP_OUT_OF_WINDOW,
            fn () => $this->verifier->verify($this->requestFor($this->vector(0)), $this->publicKey)
        );
    }

    public function testFutureTimestampWithinWindowIsAccepted(): void
    {
        $this->clock->advance(-300);
        $this->verifier->verify($this->requestFor($this->vector(0)), $this->publicKey);
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: ?string, 3: string}> */
    public static function badHeaders(): array
    {
        $nonce = 'qk2vKq3m0W0yQ1Hk8l8wXg';
        $sig = Base64Url::encode(str_repeat('s', 64));
        return [
            'timestamp missing' => [null, $nonce, $sig, SignatureException::MISSING],
            'nonce missing' => ['1767225600', null, $sig, SignatureException::MISSING],
            'signature missing' => ['1767225600', $nonce, null, SignatureException::MISSING],
            'signature empty' => ['1767225600', $nonce, '', SignatureException::MISSING],
            'timestamp not integer' => ['17672x5600', $nonce, $sig, SignatureException::MALFORMED],
            'timestamp negative' => ['-5', $nonce, $sig, SignatureException::MALFORMED],
            'timestamp float' => ['1767225600.5', $nonce, $sig, SignatureException::MALFORMED],
            'nonce too short' => ['1767225600', Base64Url::encode(str_repeat('a', 15)), $sig, SignatureException::MALFORMED],
            'nonce too long' => ['1767225600', Base64Url::encode(str_repeat('a', 65)), $sig, SignatureException::MALFORMED],
            'nonce padded' => ['1767225600', $nonce . '==', $sig, SignatureException::MALFORMED],
            'nonce std alphabet' => ['1767225600', 'qk2vKq3m0W0yQ1Hk8l8+Xg', $sig, SignatureException::MALFORMED],
            'signature wrong length' => ['1767225600', $nonce, Base64Url::encode(str_repeat('s', 63)), SignatureException::MALFORMED],
            'signature not base64url' => ['1767225600', $nonce, str_repeat('!', 86), SignatureException::MALFORMED],
        ];
    }

    #[DataProvider('badHeaders')]
    public function testMalformedHeadersAreRejected(?string $ts, ?string $nonce, ?string $sig, string $code): void
    {
        $this->assertFailsWith(
            $code,
            fn () => SignedRequest::fromHeaders('POST', '/v1/rx', '{}', $ts, $nonce, $sig)
        );
    }

    public function testMethodIsCaseNormalised(): void
    {
        $v = $this->vector(0);
        $request = SignedRequest::fromHeaders('post', $v['path'], $v['body'], $v['timestamp'], $v['nonce'], $v['signature']);
        $this->verifier->verify($request, $this->publicKey);
        $this->addToAssertionCount(1);
    }

    public function testInvalidPublicKeyLengthIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->verifier->verify($this->requestFor($this->vector(0)), 'short');
    }

    private function assertFailsWith(string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (SignatureException $e) {
            $this->assertSame($code, $e->errorCode);
            return;
        }
        $this->fail("Expected SignatureException $code");
    }
}
