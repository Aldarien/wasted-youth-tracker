<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Slim\App;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Tests\Unit\FormCommandFactoryTest;

/**
 * What the two web POSTs (POST / and POST /alerts) do today, pinned before they move onto the parent API:
 * which command a button becomes, what a refused request answers, and who the audit row names.
 */
final class WebPostCharacterizationTest extends WebTestCase
{
    /** @var list<Command> */
    private array $commands = [];
    private App $app;
    private int $parentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp('session');
        $this->parentId = (int) $this->createParent('mum')->id;
        $this->session->login($this->parentId);
    }

    /** Replaces the container's bus with one that records, before anything resolves it. */
    private function recordCommands(): void
    {
        $commands = &$this->commands;
        $recorder = new class ($commands) extends CommandBus {
            /** @param list<Command> $commands */
            public function __construct(private array &$commands)
            {
            }

            public function dispatch(Command $command): void
            {
                $this->commands[] = $command;
            }
        };
        $container = $this->app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set(CommandBus::class, $recorder);
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('consoleForms')]
    public function testEveryConsoleButtonStillBecomesItsCommand(array $body, Command $expected): void
    {
        $this->recordCommands();

        $response = $this->request($this->app, 'POST', '/', $body);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertEquals([$expected], $this->commands);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: Command}> */
    public static function consoleForms(): array
    {
        return FormCommandFactoryTest::forms();
    }

    public function testAnUnknownButtonOnTheConsoleIsA400WithNothingDone(): void
    {
        $this->recordCommands();

        $response = $this->request($this->app, 'POST', '/', ['forged' => '1', 'userId' => 'kid']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('No recognized command in request body', (string) $response->getBody());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame([], $this->commands);
    }

    public function testAnActionTheCatalogueHasButTheConsoleDoesNotListIsRefusedOnTheConsole(): void
    {
        $this->recordCommands();

        $response = $this->request($this->app, 'POST', '/', ['grantMinutes' => '1', 'userId' => 'kid', 'limitId' => '1', 'minutes' => '10']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('No recognized command in request body', (string) $response->getBody());
        $this->assertSame([], $this->commands);
    }

    public function testABadFieldOnTheConsoleIsA400NamingIt(): void
    {
        $this->recordCommands();

        $response = $this->request($this->app, 'POST', '/', ['removeLimit' => '1', 'userId' => 'kid', 'limitId' => 'four']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Missing or invalid field: limitId', (string) $response->getBody());
        $this->assertSame([], $this->commands);
    }

    public function testTheConsoleRedirectsWhereItDidBefore(): void
    {
        $this->recordCommands();

        $removed = $this->request($this->app, 'POST', '/children/kid', ['removeUser' => '1', 'userId' => 'kid']);
        $renamed = $this->request($this->app, 'POST', '/children/kid', ['renameUser' => '1', 'userId' => 'kid', 'newName' => ' lena ']);
        $stayed = $this->request($this->app, 'POST', '/children/kid', ['addClass' => '1', 'className' => 'Games'], true, ['Referer' => 'http://x/children/kid']);

        $this->assertSame('/', $removed->getHeaderLine('Location'));
        $this->assertSame('/children/lena', $renamed->getHeaderLine('Location'));
        $this->assertSame('/children/kid', $stayed->getHeaderLine('Location'));
    }

    public function testEveryAlertsButtonStillBecomesItsCommand(): void
    {
        $this->recordCommands();

        $this->request($this->app, 'POST', '/alerts', ['acknowledgeAlert' => '1', 'alertId' => '3']);
        $this->request($this->app, 'POST', '/alerts', ['acknowledgeAllAlerts' => '1']);
        $this->request($this->app, 'POST', '/alerts', ['approveTimeRequest' => '1', 'alertId' => '4', 'minutes' => '15']);
        $this->request($this->app, 'POST', '/alerts', ['saveAlertRules' => '1', 'limitReached' => '1', 'offlineMinutes' => '30', 'unclassifiedMinutes' => '20']);
        $last = $this->request($this->app, 'POST', '/alerts', ['saveAlertRules' => '1', 'offlineMinutes' => '0', 'unclassifiedMinutes' => '0']);

        $this->assertSame(303, $last->getStatusCode());
        $this->assertSame('/alerts', $last->getHeaderLine('Location'));
        $this->assertEquals([
            new AcknowledgeAlertCommand(3),
            new AcknowledgeAlertCommand(null),
            new ApproveTimeRequestCommand(4, 15),
            new SetAlertRulesCommand(true, 30, 20),
            new SetAlertRulesCommand(false, 0, 0), // a checkbox is sent only when ticked
        ], $this->commands);
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function refusedAlertsBodies(): array
    {
        return [
            'no button' => [['nothing' => '1']],
            'forged button' => [['forged' => '1', 'alertId' => '1']],
            'a catalogue action the page does not list' => [['grantMinutes' => '1', 'userId' => 'kid', 'limitId' => '1', 'minutes' => '10']],
            'another page\'s button' => [['addUser' => '1', 'userId' => 'kid']],
        ];
    }

    /** @param array<string, string> $body */
    #[DataProvider('refusedAlertsBodies')]
    public function testAnUnlistedButtonOnTheAlertsPageIsA400WithNothingDone(array $body): void
    {
        $this->recordCommands();

        $response = $this->request($this->app, 'POST', '/alerts', $body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Unknown action.', (string) $response->getBody());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame([], $this->commands);
    }

    public function testABadFieldOnTheAlertsPageIsA400NamingIt(): void
    {
        $this->recordCommands();

        $missing = $this->request($this->app, 'POST', '/alerts', ['acknowledgeAlert' => '1']);
        $range = $this->request($this->app, 'POST', '/alerts', ['saveAlertRules' => '1', 'offlineMinutes' => '99999', 'unclassifiedMinutes' => '1']);

        $this->assertSame(400, $missing->getStatusCode());
        $this->assertSame('Missing or invalid field: alertId', (string) $missing->getBody());
        $this->assertSame(400, $range->getStatusCode());
        $this->assertSame('Minutes must be whole numbers within range.', (string) $range->getBody());
        $this->assertSame([], $this->commands);
    }

    public function testTheAuditRowOfAConsolePostNamesTheSessionParentAndNoToken(): void
    {
        $this->request($this->app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $rows = $this->connection->query('SELECT parent_id, token_id, action FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame($this->parentId, (int) $rows[0]['parent_id']);
        $this->assertNull($rows[0]['token_id']);
        $this->assertSame('AddUserCommand', $rows[0]['action']);
    }

    public function testTheAuditRowOfAnAlertsPostNamesTheSessionParentAndNoToken(): void
    {
        $this->request($this->app, 'POST', '/alerts', ['saveAlertRules' => '1', 'offlineMinutes' => '30', 'unclassifiedMinutes' => '20']);

        $rows = $this->connection->query('SELECT parent_id, token_id, action FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame($this->parentId, (int) $rows[0]['parent_id']);
        $this->assertNull($rows[0]['token_id']);
        $this->assertSame('SetAlertRulesCommand', $rows[0]['action']);
    }

    public function testARefusedPostLeavesNoAuditRow(): void
    {
        $this->request($this->app, 'POST', '/', ['forged' => '1']);
        $this->request($this->app, 'POST', '/alerts', ['grantMinutes' => '1', 'userId' => 'kid', 'limitId' => '1', 'minutes' => '10']);

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }
}
