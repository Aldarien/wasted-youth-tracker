<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Command\AddDeviceCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Tests\Support\TestDevice;

final class EnrollV1Test extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp('proxy');
    }

    private function issueToken(string $name = 'Kevin PC'): string
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        $container->get(CommandBus::class)->dispatch(new AddDeviceCommand($name));
        $issued = $container->get(IssuedEnrollmentTokens::class)->take();
        $this->assertNotNull($issued);
        return $issued['token'];
    }

    /** @return array<string, mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function devices(): DeviceRepositoryInterface
    {
        return $this->app->getContainer()?->get(DeviceRepositoryInterface::class);
    }

    public function testEnrollStoresTheKeyAndReturns201(): void
    {
        $device = new TestDevice();

        $response = $this->app->handle($device->enrollRequest($this->issueToken()));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        $this->assertIsInt($body['device_id']);
        $this->assertIsInt($body['server_time']);
        $stored = $this->devices()->findById($body['device_id']);
        $this->assertSame($device->publicKey, $stored?->publicKey);
        $this->assertSame(Device::STATUS_ACTIVE, $stored?->status());
        $this->assertSame('Kevin PC', $stored?->name);
    }

    public function testTokenCannotBeReused(): void
    {
        $token = $this->issueToken();
        $this->assertSame(201, $this->app->handle((new TestDevice())->enrollRequest($token))->getStatusCode());

        $response = $this->app->handle((new TestDevice())->enrollRequest($token));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('token_invalid', $this->json($response)['error']['code']);
    }

    public function testUnknownTokenIsTokenInvalid(): void
    {
        $response = $this->app->handle((new TestDevice())->enrollRequest('not-a-real-token'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('token_invalid', $this->json($response)['error']['code']);
    }

    public function testExpiredTokenIsRejectedAndKeepsTheDeviceUnenrolled(): void
    {
        $token = $this->issueToken();
        $this->connection->rawQuery('UPDATE enrollment_tokens SET expires_at = %i', time() - 1);

        $response = $this->app->handle((new TestDevice())->enrollRequest($token));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('token_expired', $this->json($response)['error']['code']);
        $this->assertSame(Device::STATUS_PENDING, $this->devices()->all()[0]->status());
    }

    public function testSignatureMadeWithAnotherKeyIsRejected(): void
    {
        $token = $this->issueToken();
        $signer = new TestDevice();
        $claimed = new TestDevice();
        $request = $signer->enrollRequest($token, ['public_key' => $claimed->publicKey]);

        $response = $this->app->handle($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('bad_signature', $this->json($response)['error']['code']);
        $this->assertSame(Device::STATUS_PENDING, $this->devices()->all()[0]->status());
    }

    public function testStaleTimestampReturnsServerTime(): void
    {
        $response = $this->app->handle(
            (new TestDevice())->enrollRequest($this->issueToken(), [], time() - 1000)
        );

        $this->assertSame(401, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('timestamp_out_of_window', $error['code']);
        $this->assertIsInt($error['details']['server_time']);
    }

    public function testMissingSignatureHeadersAre401(): void
    {
        $request = (new TestDevice())->enrollRequest($this->issueToken())->withoutHeader('X-WYT-Signature');

        $response = $this->app->handle($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('signature_missing', $this->json($response)['error']['code']);
    }

    public function testInvalidBodyIs400WithFieldList(): void
    {
        $device = new TestDevice();
        $request = $device->request('POST', '/v1/enroll', '{"token":"x","public_key":"short"}', null, null, false);

        $response = $this->app->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['public_key'], $this->json($response)['error']['details']['fields']);
    }

    public function testReplayedEnrollRequestIsRejected(): void
    {
        $device = new TestDevice();
        $token = $this->issueToken();
        $nonce = 'AAAAAAAAAAAAAAAAAAAAAA';
        $this->assertSame(201, $this->app->handle($device->enrollRequest($token, [], null, $nonce))->getStatusCode());

        $response = $this->app->handle($device->enrollRequest($token, [], null, $nonce));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('nonce_replayed', $this->json($response)['error']['code']);
    }

    public function testKeyAlreadyEnrolledIs409AndTokenSurvives(): void
    {
        $device = new TestDevice();
        $this->assertSame(201, $this->app->handle($device->enrollRequest($this->issueToken()))->getStatusCode());
        $second = $this->issueToken('second');

        $response = $this->app->handle($device->enrollRequest($second));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('key_already_enrolled', $this->json($response)['error']['code']);
        $this->assertSame(201, $this->app->handle((new TestDevice())->enrollRequest($second))->getStatusCode());
    }
}
