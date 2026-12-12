<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ParentApiPerformTest extends ParentApiTestCase
{
    private ParentApi $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = $this->service(ParentApi::class);
    }

    public function testADailyCallerDismissesAClientErrorAndTheTokenIsAudited(): void
    {
        $this->addChild('kevin');
        $tokenId = $this->recordTokenIdentity();

        $this->api->perform(Caller::token(TokenLevel::Daily), 'dismissClientError', ['userId' => ' kevin ', 'junk' => 1]);

        $rows = $this->connection->query('SELECT action, subject, token_id FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame('DismissClientErrorCommand', $rows[0]['action']);
        $this->assertSame('kevin', $rows[0]['subject']);
        $this->assertSame($tokenId, (int) $rows[0]['token_id']);
    }

    public function testADailyCallerAcknowledgesAnAlert(): void
    {
        $tokenId = $this->recordTokenIdentity();

        $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAlert', ['alertId' => '41']);
        $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAllAlerts', []);

        $rows = $this->connection->query('SELECT action, token_id FROM audit_log ORDER BY id');
        $this->assertSame(['AcknowledgeAlertCommand', 'AcknowledgeAlertCommand'], array_column($rows, 'action'));
        $this->assertSame([$tokenId, $tokenId], array_map('intval', array_column($rows, 'token_id')));
    }

    public function testAReadCallerIsForbiddenAndNothingChanges(): void
    {
        $this->addChild('kevin');

        try {
            $this->api->perform(Caller::token(TokenLevel::Read), 'dismissClientError', ['userId' => 'kevin']);
            $this->fail('expected ActionForbidden');
        } catch (ActionForbidden $e) {
            $this->assertSame('dismissClientError', $e->action);
        }

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testAnUnknownNameIsRefusedBeforeAnythingElse(): void
    {
        $this->expectException(UnknownAction::class);

        $this->api->perform(Caller::token(TokenLevel::Read), 'noSuchAction', []);
    }

    public function testBadInputIsAnInvalidArgumentAndNothingChanges(): void
    {
        foreach ([['alertId' => 4.0], ['alertId' => true], ['alertId' => null], []] as $input) {
            try {
                $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAlert', $input);
                $this->fail('accepted ' . json_encode($input));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Missing or invalid field: alertId', $e->getMessage());
            }
        }

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testTheSignedInParentRunsAnything(): void
    {
        $this->api->perform(Caller::parent(), 'acknowledgeAllAlerts', []);

        $this->assertCount(1, $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testActionsListsWhatTheCallerMayRun(): void
    {
        $this->assertSame([], $this->api->actions(Caller::token(TokenLevel::Read)));

        $daily = $this->api->actions(Caller::token(TokenLevel::Daily));

        $this->assertSame(
            ['dismissClientError', 'acknowledgeAlert', 'acknowledgeAllAlerts', 'approveTimeRequest'],
            array_column($daily, 'name')
        );
        $this->assertSame(
            ['name' => 'approveTimeRequest', 'level' => 'daily', 'fields' => [
                ['name' => 'alertId', 'type' => 'int', 'required' => true],
                ['name' => 'minutes', 'type' => 'int', 'required' => true],
            ]],
            $daily[3]
        );
        $this->assertSame([], $daily[2]['fields']);
        $this->assertSame($daily, $this->api->actions(Caller::parent()));
    }

    /** Stands in for the token the HTTP layer has authenticated; returns its id. */
    private function recordTokenIdentity(): int
    {
        $token = $this->service(ParentTokenService::class)->all()[0];
        $this->service(TokenIdentity::class)->set($token);
        return (int) $token->id;
    }
}
