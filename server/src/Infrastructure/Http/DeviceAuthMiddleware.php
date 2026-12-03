<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Service\NonceGuard;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Security\SignatureException;
use Zieren\WYT\Domain\Security\SignatureVerifierInterface;

/**
 * Authenticates a v1 client request (docs/api/v1.md section 3.3): headers, device lookup,
 * timestamp window and Ed25519 signature, then nonce replay. On success the device is exposed
 * as the `device` request attribute and its last-seen time is updated.
 */
final class DeviceAuthMiddleware implements MiddlewareInterface
{
    public const DEVICE_ATTRIBUTE = 'device';
    public const HEADER_VERSION = 'X-WYT-Client-Version';

    public function __construct(
        private readonly DeviceRepositoryInterface $devices,
        private readonly SignatureVerifierInterface $verifier,
        private readonly NonceGuard $nonces,
        private readonly Clock $clock
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $signed = SignedRequestFactory::fromRequest($request);
            $device = $this->findDevice($request);
            $publicKey = $device->rawPublicKey();
            if ($publicKey === null || $device->id === null) {
                throw new SignatureException(SignatureException::UNKNOWN_DEVICE, 'Unknown device.');
            }
            $this->verifier->verify($signed, $publicKey);
            $this->nonces->assertFresh($device->id, $signed);
        } catch (SignatureException $exception) {
            return ApiError::fromSignature(new Response(), $exception);
        }

        // The version is a plain dotted number; anything else is ignored (it is not part of the signature).
        $reported = trim($request->getHeaderLine(self::HEADER_VERSION));
        $this->devices->touch(
            $device->id,
            $this->clock->now()->getTimestamp(),
            preg_match('/^\d{1,5}(?:\.\d{1,5}){1,3}$/', $reported) === 1 ? $reported : null
        );
        return $handler->handle($request->withAttribute(self::DEVICE_ATTRIBUTE, $device));
    }

    /** @throws SignatureException signature_missing, signature_malformed, unknown_device or device_revoked */
    private function findDevice(ServerRequestInterface $request): \Zieren\WYT\Domain\Entity\Device
    {
        if (!$request->hasHeader(SignedRequestFactory::HEADER_DEVICE)) {
            throw new SignatureException(SignatureException::MISSING, 'Missing X-WYT-Device header.');
        }
        $id = $request->getHeaderLine(SignedRequestFactory::HEADER_DEVICE);
        if (preg_match('/^[0-9]{1,10}$/', $id) !== 1) {
            throw new SignatureException(SignatureException::MALFORMED, 'X-WYT-Device must be a decimal device id.');
        }
        $device = $this->devices->findById((int) $id);
        if ($device === null || $device->publicKey === null) {
            throw new SignatureException(SignatureException::UNKNOWN_DEVICE, 'Unknown device.');
        }
        if ($device->isRevoked()) {
            throw new SignatureException(SignatureException::DEVICE_REVOKED, 'Device has been revoked.');
        }
        return $device;
    }
}
