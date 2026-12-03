<?php

namespace Zieren\WYT\Tests\Integration;

use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Command\AddDeviceCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\RevokeDeviceCommand;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\IssuedEnrollmentTokens;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Security\Base64Url;
use Zieren\WYT\Tests\Support\TestDevice;

/** DeviceAuthMiddleware on /v1/config and /v1/rx, end to end through the real app. */
final class DeviceAuthTest extends WebTestCase
{
    private App $app;
    private TestDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp('proxy');
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->device = $this->enroll('kevin');
    }

    private function enroll(?string $childId): TestDevice
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        $container->get(CommandBus::class)->dispatch(new AddDeviceCommand('PC', $childId));
        $issued = $container->get(IssuedEnrollmentTokens::class)->take();
        $this->assertNotNull($issued);
        $device = new TestDevice();
        $response = $this->app->handle($device->enrollRequest($issued['token']));
        $this->assertSame(201, $response->getStatusCode());
        $device->deviceId = $this->json($response)['device_id'];
        return $device;
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function errorCode(ResponseInterface $response): string
    {
        return $this->json($response)['error']['code'];
    }

    private function rxBody(): string
    {
        return json_encode([
            'account' => ['sid' => 'S-1-5-21-1-2-3-1001', 'name' => 'whoever'],
            'last_error' => '',
            'windows' => [['title' => 'Notepad', 'hostname' => null, 'process' => 'notepad.exe']],
        ], JSON_THROW_ON_ERROR);
    }

    private function config(TestDevice $device): ResponseInterface
    {
        return $this->app->handle($device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001'));
    }

    public function testSignedConfigRequestSucceedsAndRecordsLastSeen(): void
    {
        $response = $this->config($this->device);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('mapped', $this->json($response)['account']['status']);
        $stored = $this->app->getContainer()?->get(DeviceRepositoryInterface::class)->findById((int) $this->device->deviceId);
        $this->assertNotNull($stored?->lastSeenAt);
    }

    public function testTheReportedClientVersionIsStoredAndUpdated(): void
    {
        $stored = fn (): ?string => $this->app->getContainer()?->get(DeviceRepositoryInterface::class)->findById((int) $this->device->deviceId)?->clientVersion;
        $send = fn (?string $version) => $this->app->handle(
            $version === null
                ? $this->device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001')
                : $this->device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001')->withHeader('X-WYT-Client-Version', $version)
        );

        $this->assertNull($stored());
        $this->assertSame(200, $send('0.1.9')->getStatusCode());
        $this->assertSame('0.1.9', $stored());
        $send('0.1.10');
        $this->assertSame('0.1.10', $stored(), 'an upgrade shows');
        $send('rubbish; DROP TABLE');
        $this->assertSame('0.1.10', $stored(), 'a malformed value is ignored');
        $send(null);
        $this->assertSame('0.1.10', $stored(), 'a client that does not report keeps the last version');
    }

    public function testSignedRxRequestUsesTheDevicesDefaultChild(): void
    {
        $response = $this->app->handle($this->device->request('POST', '/v1/rx', $this->rxBody()));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        $this->assertSame('mapped', $body['account']['status']);
        $this->assertNotEmpty($body['limits'], 'the child kevin has limits');
        $row = $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM activity WHERE user = %s', 'kevin');
        $this->assertSame(1, (int) ($row['c'] ?? 0));
    }

    public function testRequestFieldsCannotChooseTheChild(): void
    {
        $this->connection->insert('users', ['id' => 'other']);

        $this->app->handle($this->device->request('POST', '/v1/rx', $this->rxBody()));

        $row = $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM activity WHERE user = %s', 'other');
        $this->assertSame(0, (int) ($row['c'] ?? 0));
    }

    public function testDeviceWithoutChildIsUnassignedAndRecordsNothing(): void
    {
        $loose = $this->enroll(null);

        $response = $this->app->handle($loose->request('POST', '/v1/rx', $this->rxBody()));

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('unassigned', $body['account']['status']);
        $this->assertSame([], $body['limits']);
        $this->assertSame([['limit_ids' => []]], $body['windows']);
        $row = $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM activity');
        $this->assertSame(0, (int) ($row['c'] ?? 0));
    }

    public function testUnsignedRequestsAreRejected(): void
    {
        $get = $this->app->handle(new \Nyholm\Psr7\ServerRequest('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001'));
        $post = $this->app->handle(new \Nyholm\Psr7\ServerRequest('POST', '/v1/rx'));

        $this->assertSame(401, $get->getStatusCode());
        $this->assertSame('signature_missing', $this->errorCode($get));
        $this->assertSame(401, $post->getStatusCode());
    }

    public function testMissingDeviceHeaderIsRejected(): void
    {
        $request = $this->device->request('GET', '/v1/config?sid=S-1', '', null, null, false);

        $this->assertSame('signature_missing', $this->errorCode($this->app->handle($request)));
    }

    public function testUnknownDeviceIsRejected(): void
    {
        $stranger = new TestDevice();
        $stranger->deviceId = 9999;

        $response = $this->config($stranger);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('unknown_device', $this->errorCode($response));
    }

    public function testPendingDeviceCannotAuthenticate(): void
    {
        $container = $this->app->getContainer();
        $container?->get(CommandBus::class)->dispatch(new AddDeviceCommand('Pending'));
        $pending = new TestDevice();
        $pending->deviceId = $container?->get(IssuedEnrollmentTokens::class)->take()['deviceId'];

        $this->assertSame('unknown_device', $this->errorCode($this->config($pending)));
    }

    public function testRevokedDeviceIsRejectedEvenWithAValidSignature(): void
    {
        $this->assertSame(200, $this->config($this->device)->getStatusCode());

        $this->app->getContainer()?->get(CommandBus::class)
            ->dispatch(new RevokeDeviceCommand((int) $this->device->deviceId));

        foreach ([$this->config($this->device), $this->app->handle($this->device->request('POST', '/v1/rx', $this->rxBody()))] as $response) {
            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('device_revoked', $this->errorCode($response));
        }
    }

    public function testRevokingAnUnknownDeviceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app->getContainer()?->get(CommandBus::class)->dispatch(new RevokeDeviceCommand(4242));
    }

    public function testSignatureFromAnotherKeyIsRejected(): void
    {
        $impostor = new TestDevice();
        $impostor->deviceId = $this->device->deviceId;

        $response = $this->config($impostor);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('bad_signature', $this->errorCode($response));
    }

    public function testTamperedBodyIsRejected(): void
    {
        $request = $this->device->request('POST', '/v1/rx', $this->rxBody());
        $request = $request->withBody(\Nyholm\Psr7\Stream::create($this->rxBody() . ' '));

        $this->assertSame('bad_signature', $this->errorCode($this->app->handle($request)));
    }

    public function testTamperedQueryIsRejected(): void
    {
        $request = $this->device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001');
        $request = $request->withUri($request->getUri()->withQuery('sid=S-1-5-21-9-9-9-1001'));

        $this->assertSame('bad_signature', $this->errorCode($this->app->handle($request)));
    }

    public function testStaleTimestampIsRejectedWithServerTime(): void
    {
        $response = $this->app->handle(
            $this->device->request('GET', '/v1/config?sid=S-1', '', time() - 301)
        );

        $this->assertSame(401, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('timestamp_out_of_window', $error['code']);
        $this->assertIsInt($error['details']['server_time']);
    }

    public function testReplayedRequestIsRejected(): void
    {
        $nonce = Base64Url::encode(random_bytes(16));
        $first = $this->app->handle($this->device->request('GET', '/v1/config?sid=S-1', '', null, $nonce));
        $replay = $this->app->handle($this->device->request('GET', '/v1/config?sid=S-1', '', null, $nonce));

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(401, $replay->getStatusCode());
        $this->assertSame('nonce_replayed', $this->errorCode($replay));
    }

    public function testBadSignaturesDoNotFillTheNonceStore(): void
    {
        $impostor = new TestDevice();
        $impostor->deviceId = $this->device->deviceId;
        $before = (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM request_nonces')['c'];

        $this->config($impostor);

        $after = (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS c FROM request_nonces')['c'];
        $this->assertSame($before, $after);
    }

    public function testLegacyEndpointsStayUnauthenticated(): void
    {
        $response = $this->app->handle(new \Nyholm\Psr7\ServerRequest('GET', '/config'));

        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(400, $response->getStatusCode());
    }
}
