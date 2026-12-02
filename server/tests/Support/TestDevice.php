<?php

namespace Zieren\WYT\Tests\Support;

use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Domain\Security\SignedRequest;

/** A fake client: an Ed25519 key pair that signs v1 requests the way the Rust service will. */
final class TestDevice
{
    public readonly string $publicKey;
    private readonly string $secretKey;
    public ?int $deviceId = null;

    public function __construct()
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = Base64Url::encode(sodium_crypto_sign_publickey($pair));
    }

    public function request(
        string $method,
        string $target,
        string $body = '',
        ?int $timestamp = null,
        ?string $nonce = null,
        bool $withDevice = true
    ): ServerRequest {
        $timestamp ??= time();
        $nonce ??= Base64Url::encode(random_bytes(16));
        $canonical = SignedRequest::canonicalString($method, $target, (string) $timestamp, $nonce, $body);
        $signature = sodium_crypto_sign_detached($canonical, $this->secretKey);

        $request = (new ServerRequest($method, $target))
            ->withHeader('X-WYT-Timestamp', (string) $timestamp)
            ->withHeader('X-WYT-Nonce', $nonce)
            ->withHeader('X-WYT-Signature', Base64Url::encode($signature));
        if ($withDevice && $this->deviceId !== null) {
            $request = $request->withHeader('X-WYT-Device', (string) $this->deviceId);
        }
        if ($body !== '') {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody(Stream::create($body));
        }
        return $request;
    }

    /** @param array<string, mixed> $fields */
    public function enrollRequest(string $token, array $fields = [], ?int $timestamp = null, ?string $nonce = null): ServerRequest
    {
        $body = json_encode(
            $fields + ['token' => $token, 'public_key' => $this->publicKey, 'device_name' => 'KEVIN-PC'],
            JSON_THROW_ON_ERROR
        );
        return $this->request('POST', '/v1/enroll', $body, $timestamp, $nonce, false);
    }
}
