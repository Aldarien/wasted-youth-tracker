<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Slim\App;
use Zieren\WYT\Application\Service\UninstallCodeService;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\TestDevice;

/** P3-12.6: parent issues an uninstall code, the device redeems it with a signed request. */
final class UninstallCodeTest extends WebTestCase
{
    private const NOW = 1767225600;

    private App $app;
    private FrozenClock $clock;
    private TestDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->clock = new FrozenClock((new DateTimeImmutable())->setTimestamp(self::NOW));
        $this->app->getContainer()?->set(Clock::class, $this->clock);
        $this->device = $this->enrolledDevice();
    }

    private function enrolledDevice(): TestDevice
    {
        $html = (string) $this->request($this->app, 'POST', '/devices', ['deviceName' => 'Kevin PC'])->getBody();
        $this->assertSame(1, preg_match('#<code id="enrollment-token"[^>]*>([^<]+)</code>#', $html, $m));
        $device = new TestDevice();
        $response = $this->app->handle($device->enrollRequest($m[1], [], self::NOW));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $device->deviceId = (int) json_decode((string) $response->getBody(), true)['device_id'];
        return $device;
    }

    private function devices(): DeviceRepositoryInterface
    {
        return $this->app->getContainer()?->get(DeviceRepositoryInterface::class);
    }

    private function issue(): string
    {
        $response = $this->request($this->app, 'POST', '/devices/' . $this->device->deviceId . '/uninstall-code');
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, preg_match('#<code id="uninstall-code"[^>]*>([^<]+)</code>#', (string) $response->getBody(), $m));
        return $m[1];
    }

    /** @return \Psr\Http\Message\ResponseInterface */
    private function redeem(string $code, ?TestDevice $as = null)
    {
        $body = json_encode(['code' => $code], JSON_THROW_ON_ERROR);
        return $this->app->handle(($as ?? $this->device)->request('POST', '/v1/uninstall', $body, self::NOW));
    }

    /** @return array<string, mixed> */
    private function errorOf(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['error'];
    }

    public function testParentSeesTheCodeOnceInAnUncacheablePage(): void
    {
        $response = $this->request($this->app, 'POST', '/devices/' . $this->device->deviceId . '/uninstall-code');

        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertStringContainsString('shown only once', (string) $response->getBody());
        $code = $this->issue();
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{5}-[A-HJKMNP-Z2-9]{5}$/', $code);
        $dashboard = (string) $this->request($this->app, 'GET', '/')->getBody();
        $this->assertStringNotContainsString($code, $dashboard);
        $this->assertStringContainsString('/uninstall-code', $dashboard, 'the button is on the devices list');
    }

    public function testOnlyTheHashIsStored(): void
    {
        $code = $this->issue();

        $row = $this->connection->queryFirstRow('SELECT * FROM uninstall_codes');
        $this->assertNotNull($row);
        $this->assertSame(UninstallCodeService::hash((int) $this->device->deviceId, str_replace('-', '', $code)), $row['code_hash']);
        $this->assertStringNotContainsString(str_replace('-', '', $code), (string) json_encode($row));
        $this->assertSame(self::NOW + 1800, (int) $row['expires_at']);
    }

    public function testRedeemingRevokesTheDeviceAndMarksItUninstalled(): void
    {
        $code = $this->issue();

        $response = $this->redeem($code);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['ok' => true], json_decode((string) $response->getBody(), true));
        $this->assertTrue($this->devices()->findById((int) $this->device->deviceId)?->isRevoked());
        $this->assertStringContainsString('uninstalled', (string) $this->request($this->app, 'GET', '/')->getBody());
        $next = $this->app->handle($this->device->request('GET', '/v1/config?sid=S-1-5-21-1-2-3-1001', '', self::NOW));
        $this->assertSame('device_revoked', $this->errorOf($next)['code']);
    }

    public function testCodeIsSingleUse(): void
    {
        $code = $this->issue();
        $this->assertSame(200, $this->redeem($code)->getStatusCode());

        $again = $this->redeem($code);

        // The device is revoked now, so the second call stops at the signature layer.
        $this->assertSame(401, $again->getStatusCode());
        $this->connection->rawQuery('UPDATE devices SET revoked_at = NULL');
        $this->assertSame('uninstall_code_invalid', $this->errorOf($this->redeem($code))['code']);
    }

    public function testCodeIsAcceptedInAnyCaseAndSeparators(): void
    {
        $code = $this->issue();

        $response = $this->redeem(' ' . strtolower(str_replace('-', ' ', $code)) . ' ');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testWrongCodeAndNoCodeLookTheSame(): void
    {
        $noCode = $this->errorOf($this->redeem('ABCDE-FGHJK'));
        $this->issue();
        $wrong = $this->errorOf($this->redeem('ABCDE-FGHJK'));

        $this->assertSame('uninstall_code_invalid', $noCode['code']);
        $this->assertSame($noCode, $wrong, 'no information about whether a code exists');
        $this->assertFalse($this->devices()->findById((int) $this->device->deviceId)?->isRevoked());
    }

    public function testExpiredCodeIsRejectedAndTheDeviceKeepsWorking(): void
    {
        $code = $this->issue();
        $this->connection->rawQuery('UPDATE uninstall_codes SET expires_at = %i', self::NOW);

        $response = $this->redeem($code);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('uninstall_code_expired', $this->errorOf($response)['code']);
        $this->assertFalse($this->devices()->findById((int) $this->device->deviceId)?->isRevoked());
    }

    public function testCodeIsBurnedAfterFiveWrongGuesses(): void
    {
        $code = $this->issue();
        for ($i = 0; $i < UninstallCodeService::MAX_FAILED_ATTEMPTS; $i++) {
            $this->assertSame('uninstall_code_invalid', $this->errorOf($this->redeem('AAAAA-AAAA' . $i))['code']);
        }

        $response = $this->redeem($code);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('uninstall_code_invalid', $this->errorOf($response)['code'], 'even the right code is dead');
        $this->assertFalse($this->devices()->findById((int) $this->device->deviceId)?->isRevoked());
    }

    public function testANewCodeReplacesTheOldOneAndResetsTheAttempts(): void
    {
        $first = $this->issue();
        $this->redeem('WRONG-WRONG');
        $second = $this->issue();

        $this->assertSame('uninstall_code_invalid', $this->errorOf($this->redeem($first))['code']);
        $this->assertSame(200, $this->redeem($second)->getStatusCode());
    }

    public function testACodeOfAnotherDeviceDoesNotWork(): void
    {
        $code = $this->issue();
        $other = $this->enrolledDevice();

        $response = $this->redeem($code, $other);

        $this->assertSame('uninstall_code_invalid', $this->errorOf($response)['code']);
        $this->assertFalse($this->devices()->findById((int) $this->device->deviceId)?->isRevoked());
    }

    public function testRequestNeedsAValidBody(): void
    {
        foreach (['{}', '[]', '{"code":""}', '{"code":5}', 'nope'] as $body) {
            $response = $this->app->handle($this->device->request('POST', '/v1/uninstall', $body, self::NOW));
            $this->assertSame(400, $response->getStatusCode(), $body);
            $this->assertSame(['fields' => ['code']], $this->errorOf($response)['details']);
        }
    }

    public function testRequestMustBeSignedByTheDevice(): void
    {
        $this->issue();
        $request = $this->device->request('POST', '/v1/uninstall', '{"code":"AAAAA-AAAAA"}', self::NOW)
            ->withoutHeader('X-WYT-Signature');

        $this->assertSame(401, $this->app->handle($request)->getStatusCode());
    }

    public function testIssuingNeedsTheCsrfTokenAndAParentSession(): void
    {
        $url = '/devices/' . $this->device->deviceId . '/uninstall-code';
        $this->assertSame(403, $this->request($this->app, 'POST', $url, [], false)->getStatusCode());
        $this->session->logout();
        $response = $this->request($this->app, 'POST', $url);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame(0, (int) $this->connection->queryFirstRow('SELECT COUNT(*) AS n FROM uninstall_codes')['n']);
    }

    public function testNoCodeForAPendingRevokedOrUnknownDevice(): void
    {
        $this->assertSame(400, $this->request($this->app, 'POST', '/devices/999/uninstall-code')->getStatusCode());
        $this->assertSame(404, $this->request($this->app, 'POST', '/devices/abc/uninstall-code')->getStatusCode());
        $this->connection->rawQuery('UPDATE devices SET revoked_at = 1');
        $this->assertSame(
            400,
            $this->request($this->app, 'POST', '/devices/' . $this->device->deviceId . '/uninstall-code')->getStatusCode()
        );
    }

    public function testIssuingAndRedeemingAreAuditedWithoutTheCode(): void
    {
        $code = $this->issue();
        $this->redeem($code);

        $rows = $this->connection->query('SELECT action, subject, detail FROM audit_log ORDER BY id');
        $actions = array_column($rows, 'action');
        $this->assertContains('IssueUninstallCodeCommand', $actions);
        $this->assertContains('DeviceUninstalled', $actions);
        $this->assertStringNotContainsString(str_replace('-', '', $code), (string) json_encode($rows));
    }
}
