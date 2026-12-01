<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

/**
 * P2-4.2: replays docs/api/fixtures/*.json against the real v1 routes, so the
 * server and the Rust client are tested against the same bytes (see the fixtures README).
 */
final class ApiContractFixturesTest extends WebTestCase
{
    private const FILES = ['enroll', 'config', 'rx', 'rx-batch', 'uninstall'];

    /** @return array<string, mixed> */
    private static function load(string $file): array
    {
        // server/ is mounted at /app in the gate with docs at /docs; locally docs is a sibling.
        foreach ([dirname(__DIR__, 3) . '/docs', dirname(__DIR__, 2) . '/docs'] as $docs) {
            $path = $docs . '/api/fixtures/' . $file . '.json';
            if (is_file($path)) {
                return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            }
        }
        self::fail('fixture not found: ' . $file);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function cases(): array
    {
        $out = [];
        foreach (self::FILES as $file) {
            $document = self::load($file);
            foreach ($document['cases'] as $case) {
                $case['state'] = array_replace($document['state'] ?? [], $case['state'] ?? []);
                $out[$file . '/' . $case['name']] = [$document, $case];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testServerAnswersTheFixture(array $document, array $case): void
    {
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set(Clock::class, new FrozenClock(new DateTimeImmutable('@' . $document['now'])));
        $this->seed($container, $case['state'], $document['now']);

        $request = new ServerRequest($case['request']['method'], $case['request']['target']);
        foreach ($case['request']['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($case['request']['body'] !== '') {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody(Stream::create($case['request']['body']));
        }

        $response = $app->handle($request);

        $this->assertSame($case['response']['status'], $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $actual = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertMatches($case['response']['body'], $actual, $case['name']);
    }

    public function testFixturesCoverEveryAuthAndEnrollmentErrorCode(): void
    {
        $codes = [];
        foreach (self::FILES as $file) {
            foreach (self::load($file)['cases'] as $case) {
                $codes[] = $case['response']['body']['error']['code'] ?? null;
            }
        }
        foreach ([
            'invalid_request', 'signature_missing', 'timestamp_out_of_window', 'unknown_device', 'device_revoked',
            'bad_signature', 'nonce_replayed', 'token_invalid', 'token_expired', 'key_already_enrolled',
            'clock_skew', 'sample_too_old', 'uninstall_code_invalid', 'uninstall_code_expired',
        ] as $code) {
            $this->assertContains($code, $codes, "no fixture case for $code");
        }
    }

    public function testCaseNamesAreUnique(): void
    {
        $names = [];
        foreach (self::FILES as $file) {
            foreach (self::load($file)['cases'] as $case) {
                $names[] = $case['name'];
            }
        }
        $this->assertSame(array_unique($names), $names);
    }

    /** @param array<string, mixed> $state */
    private function seed(\DI\Container $container, array $state, int $now): void
    {
        $users = $container->get(UserManagementServiceInterface::class);
        foreach ($state['users'] ?? [] as $userId) {
            $users->addUser($userId);
        }
        $config = $container->get(ConfigRepositoryInterface::class);
        foreach ($state['global_config'] ?? [] as $key => $value) {
            $config->setGlobalConfig($key, $value);
        }
        foreach ($state['user_config'] ?? [] as $userId => $values) {
            foreach ($values as $key => $value) {
                $config->setUserConfig($userId, $key, $value);
            }
        }
        foreach ($state['limit_config'] ?? [] as $limitId => $values) {
            foreach ($values as $key => $value) {
                $config->setLimitConfig((int) $limitId, $key, $value);
            }
        }
        foreach ($state['devices'] ?? [] as $device) {
            $this->connection->insert('devices', [
                'id' => $device['id'],
                'name' => $device['name'],
                'public_key' => $device['public_key'],
                'default_user_id' => $device['default_user_id'],
                'created_at' => $now - 1000,
                'enrolled_at' => $device['public_key'] === null ? null : $now - 900,
                'last_seen_at' => null,
                'revoked_at' => $device['revoked'] ? $now - 10 : null,
            ]);
        }
        foreach ($state['accounts'] ?? [] as $account) {
            $this->connection->insert('device_accounts', [
                'device_id' => $account['device_id'],
                'windows_sid' => $account['sid'],
                'windows_name' => $account['name'],
                'user_id' => $account['user_id'],
                'mode' => $account['mode'],
                'first_seen_at' => $now - 500,
                'last_seen_at' => $now - 500,
            ]);
        }
        foreach ($state['enrollment_tokens'] ?? [] as $token) {
            $this->connection->insert('enrollment_tokens', [
                'token_hash' => hash('sha256', $token['token']),
                'device_id' => $token['device_id'],
                'created_at' => $now - 100,
                'expires_at' => $token['expires_at'],
                'used_at' => $token['used_at'],
            ]);
        }
        foreach ($state['uninstall_codes'] ?? [] as $code) {
            $this->connection->insert('uninstall_codes', [
                'device_id' => $code['device_id'],
                'code_hash' => \Zieren\WYT\Application\Service\UninstallCodeService::hash(
                    $code['device_id'],
                    \Zieren\WYT\Application\Service\UninstallCodeService::normalize($code['code'])
                ),
                'created_at' => $now - 600,
                'expires_at' => $code['expires_at'],
                'failed_attempts' => $code['failed_attempts'],
                'used_at' => $code['used_at'],
            ]);
        }
        foreach ($state['batch_keys'] ?? [] as $key) {
            $this->connection->insert('rx_batches', [
                'device_id' => $key['device_id'],
                'idempotency_key' => $key['key'],
                'expires_at' => $key['expires_at'],
            ]);
        }
        foreach ($state['nonces'] ?? [] as $nonce) {
            $this->connection->insert('request_nonces', [
                'device_id' => $nonce['device_id'],
                'nonce' => $nonce['nonce'],
                'expires_at' => $nonce['expires_at'],
            ]);
        }
    }

    /** Recursive equality where the string "*" in the expectation matches any string. */
    private function assertMatches(mixed $expected, mixed $actual, string $path): void
    {
        if ($expected === '*') {
            $this->assertIsString($actual, $path);
            return;
        }
        if (!is_array($expected)) {
            $this->assertSame($expected, $actual, $path);
            return;
        }
        $this->assertIsArray($actual, $path);
        if (array_is_list($expected)) {
            $this->assertCount(count($expected), $actual, $path);
        } else {
            $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($actual), "$path keys");
        }
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $actual, $path);
            $this->assertMatches($value, $actual[$key], $path . '.' . $key);
        }
    }
}
