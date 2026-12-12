<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Security\TokenLevel;

/** POST /api/parent/v1/actions/{name} and GET /api/parent/v1/actions, end to end. */
final class ParentApiActionsTest extends ParentApiTestCase
{
    private function secretOf(TokenLevel $level): string
    {
        return $this->token($this->app, $level);
    }

    /** @param array<array-key, mixed> $body */
    private function post(string $name, array $body, TokenLevel $level = TokenLevel::Manage): ResponseInterface
    {
        return $this->apiPost($this->app, "/actions/$name", $this->secretOf($level), $body);
    }

    /** @return array{code: string, message: string} */
    private function error(ResponseInterface $response, int $status): array
    {
        $body = (string) $response->getBody();
        $this->assertSame($status, $response->getStatusCode(), $body);
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error'];
    }

    private function auditRows(): int
    {
        return count($this->connection->query('SELECT id FROM audit_log'));
    }

    private function overrideRows(): int
    {
        return count($this->connection->query('SELECT limit_id FROM overrides'));
    }

    private function limitWithMinutes(string $user, string $minutes = '30'): int
    {
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit($user, 'Games');
        $this->service(ConfigRepositoryInterface::class)->setLimitConfig($limitId, 'minutes_day', $minutes);
        return $limitId;
    }

    public function testNoTokenIsUnauthorized(): void
    {
        $request = new \Nyholm\Psr7\ServerRequest('POST', '/api/parent/v1/actions/acknowledgeAllAlerts', ['Content-Type' => 'application/json'], '{}');

        $response = $this->app->handle($request);

        $this->assertSame('unauthorized', $this->error($response, 401)['code']);
    }

    public function testAWrongTokenIsUnauthorized(): void
    {
        $response = $this->apiPostRaw($this->app, '/actions/acknowledgeAllAlerts', 'wrong', '{}', 'application/json');

        $this->assertSame('unauthorized', $this->error($response, 401)['code']);
    }

    public function testListingActionsWithoutATokenIsUnauthorized(): void
    {
        $response = $this->app->handle(new \Nyholm\Psr7\ServerRequest('GET', '/api/parent/v1/actions'));

        $this->assertSame('unauthorized', $this->error($response, 401)['code']);
    }

    public function testListingActionsWithAWrongTokenIsUnauthorized(): void
    {
        $response = $this->apiGet($this->app, '/actions', 'wrong');

        $this->assertSame('unauthorized', $this->error($response, 401)['code']);
    }

    public function testADailyTokenRunsAnActionAndTheAuditNamesIt(): void
    {
        $this->addChild('kevin');

        $response = $this->post('dismissClientError', ['userId' => 'kevin'], TokenLevel::Daily);

        $this->assertSame(['status' => 'done'], $this->json($response));
        $rows = $this->connection->query('SELECT action, token_id FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame('DismissClientErrorCommand', $rows[0]['action']);
        $this->assertNotNull($rows[0]['token_id']);
    }

    public function testAnEmptyObjectIsABodyForAnActionWithoutFields(): void
    {
        $response = $this->apiPostRaw($this->app, '/actions/acknowledgeAllAlerts', $this->secretOf(TokenLevel::Daily), '{}', 'application/json; charset=utf-8');

        $this->assertSame(['status' => 'done'], $this->json($response));
    }

    public function testAReadTokenIsForbidden(): void
    {
        $this->addChild('kevin');

        $error = $this->error($this->post('dismissClientError', ['userId' => 'kevin'], TokenLevel::Read), 403);

        $this->assertSame('forbidden', $error['code']);
        $this->assertSame(0, $this->auditRows());
    }

    public function testAnActionNoTokenMayRunIsForbidden(): void
    {
        $this->addChild('kevin');

        $error = $this->error($this->post('removeUser', ['userId' => 'kevin']), 403);

        $this->assertSame('forbidden', $error['code']);
        $this->assertSame('This token may not run that action.', $error['message']);
        $this->assertSame(0, $this->auditRows());
    }

    public function testARefusedSettingKeyIsNotEchoedInTheAnswer(): void
    {
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setGlobalConfig('retention.days', '365');

        $error = $this->error($this->post('setGlobalConfig', ['configKey' => 'retention.days', 'configValue' => '1']), 403);

        $this->assertSame('forbidden', $error['code']);
        $this->assertSame('That setting cannot be changed with a token.', $error['message']);
        $this->assertSame('365', $config->getGlobalConfigValue('retention.days'));
        $this->assertSame(0, $this->auditRows());
    }

    public function testAnUnknownActionIsNotFoundAndItsNameIsNotEchoed(): void
    {
        $error = $this->error($this->post('noSuchAction', []), 404);

        $this->assertSame('not_found', $error['code']);
        $this->assertStringNotContainsString('noSuchAction', $error['message']);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function badBodies(): array
    {
        return [
            'empty list' => ['[]', 'application/json'],
            'list' => ['[1, 2]', 'application/json'],
            'string' => ['"x"', 'application/json'],
            'number' => ['5', 'application/json'],
            'null' => ['null', 'application/json'],
            'invalid json' => ['{"userId":', 'application/json'],
            'empty body' => ['', 'application/json'],
            'form content type' => ['userId=kevin', 'application/x-www-form-urlencoded'],
            'json text as plain text' => ['{}', 'text/plain'],
            'no content type' => ['{}', null],
        ];
    }

    #[DataProvider('badBodies')]
    public function testABodyThatIsNotAJsonObjectIsAnInvalidRequest(string $body, ?string $contentType): void
    {
        $response = $this->apiPostRaw($this->app, '/actions/acknowledgeAllAlerts', $this->secretOf(TokenLevel::Daily), $body, $contentType);

        $this->assertSame('invalid_request', $this->error($response, 400)['code']);
        $this->assertSame(0, $this->auditRows());
    }

    public function testAMissingFieldIsAnInvalidRequestNamingIt(): void
    {
        $error = $this->error($this->post('dismissClientError', [], TokenLevel::Daily), 400);

        $this->assertSame('invalid_request', $error['code']);
        $this->assertSame('Missing or invalid field: userId', $error['message']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badMinutes(): array
    {
        return [
            'float' => [1.5], 'true' => [true], 'null' => [null], 'array' => [[5]], 'text' => ['soon'],
            'zero' => [0], 'too many' => [241], 'negative' => [-5],
        ];
    }

    #[DataProvider('badMinutes')]
    public function testGrantMinutesRefusesBadMinutesAndChangesNothing(mixed $minutes): void
    {
        $this->addChild('kevin');
        $limitId = $this->limitWithMinutes('kevin');

        $response = $this->post('grantMinutes', ['userId' => 'kevin', 'limitId' => $limitId, 'minutes' => $minutes], TokenLevel::Daily);

        $this->assertSame('invalid_request', $this->error($response, 400)['code']);
        $this->assertSame(0, $this->auditRows());
        $this->assertSame(0, $this->overrideRows());
    }

    public function testGrantMinutesRunsAndAnotherChildsLimitIsNotFound(): void
    {
        $this->addChild('kevin');
        $this->addChild('lena');
        $kevins = $this->limitWithMinutes('kevin');
        $lenas = $this->limitWithMinutes('lena');

        $error = $this->error($this->post('grantMinutes', ['userId' => 'kevin', 'limitId' => $lenas, 'minutes' => 10], TokenLevel::Daily), 404);
        $this->assertSame('not_found', $error['code']);
        $this->assertSame(0, $this->overrideRows());

        $done = $this->post('grantMinutes', ['userId' => 'kevin', 'limitId' => (string) $kevins, 'minutes' => '10'], TokenLevel::Daily);
        $this->assertSame(['status' => 'done'], $this->json($done));
        $this->assertCount(1, $this->connection->query('SELECT limit_id FROM overrides WHERE limit_id = %i', $kevins));
    }

    public function testGrantMinutesForALimitWithoutDailyMinutesIsRefusedAndLeavesOverridesAlone(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');

        $error = $this->error($this->post('grantMinutes', ['userId' => 'kevin', 'limitId' => $limitId, 'minutes' => 10], TokenLevel::Daily), 400);

        $this->assertSame('invalid_request', $error['code']);
        $this->assertSame(0, $this->overrideRows());
    }

    public function testADailyTokenCannotUnlockAnotherDayAndAnImpossibleDateIsInvalid(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');

        $forbidden = $this->post('unlockOverride', ['userId' => 'kevin', 'overrideDate' => $yesterday, 'limitId' => $limitId], TokenLevel::Daily);
        $this->assertSame('forbidden', $this->error($forbidden, 403)['code']);
        $impossible = $this->post('clearOverrides', ['userId' => 'kevin', 'overrideDate' => '2026-02-31', 'limitId' => $limitId], TokenLevel::Daily);
        $this->assertSame('invalid_request', $this->error($impossible, 400)['code']);
        $this->assertSame(0, $this->auditRows());
    }

    public function testADomainRefusalIsAnInvalidRequestWithTheAppsOwnSentence(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $input = ['userId' => 'kevin', 'overrideDate' => date('Y-m-d'), 'limitId' => $limitId, 'slots' => 'whenever'];

        $error = $this->error($this->post('setOverrideSlots', $input), 400);

        $this->assertSame('invalid_request', $error['code']);
        $this->assertStringContainsString('whenever', $error['message']);
        $this->assertSame(0, $this->overrideRows());
    }

    public function testGetActionsListsOnlyWhatTheTokenMayRun(): void
    {
        $read = $this->json($this->apiGet($this->app, '/actions', $this->secretOf(TokenLevel::Read)));
        $this->assertSame(['actions' => []], $read);

        $manage = $this->json($this->apiGet($this->app, '/actions', $this->secretOf(TokenLevel::Manage)));

        $byName = array_column($manage['actions'], null, 'name');
        $this->assertSame(
            ['name' => 'addLimit', 'level' => 'manage', 'fields' => [
                ['name' => 'userId', 'type' => 'string', 'required' => true],
                ['name' => 'limitName', 'type' => 'string', 'required' => true],
            ]],
            $byName['addLimit']
        );
        $this->assertArrayHasKey('grantMinutes', $byName);
        $ruleMinutes = array_values(array_filter($byName['addAccessRule']['fields'], static fn (array $f): bool => $f['name'] === 'ruleMinutes'));
        $this->assertSame(
            [['name' => 'ruleMinutes', 'type' => 'int', 'required' => false, 'note' => 'Required when ruleMode is except, 1 to 1440']],
            $ruleMinutes
        );
        foreach (['removeUser', 'revokeDevice', 'assignAccount', 'untrackAccount', 'unassignAccount', 'setRetention', 'prune'] as $never) {
            $this->assertArrayNotHasKey($never, $byName);
        }
    }

    public function testTheRoutesDoNotExistInProxyMode(): void
    {
        $app = $this->buildApp('proxy');

        $this->assertSame('not_found', $this->error($this->apiPost($app, '/actions/acknowledgeAllAlerts', 'x', []), 404)['code']);
        $this->assertSame('not_found', $this->error($this->apiGet($app, '/actions', 'x'), 404)['code']);
    }

    public function testOtherMethodsAreNotAllowed(): void
    {
        $response = $this->apiGet($this->app, '/actions/acknowledgeAllAlerts', $this->secretOf(TokenLevel::Daily));

        $this->assertSame('method_not_allowed', $this->error($response, 405)['code']);
    }
}
