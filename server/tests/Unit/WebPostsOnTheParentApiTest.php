<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Action\PostAlertsAction;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Command\ConsoleButtons;

/** The web POSTs hand the button to the parent API as the signed-in parent, and a refusal there is still a 400. */
final class WebPostsOnTheParentApiTest extends TestCase
{
    public function testTheConsolePerformsTheFirstButtonAsTheSessionParent(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->once())->method('perform')->with(
            $this->callback(static fn (Caller $caller): bool => !$caller->isToken()),
            'addUser',
            ['removeUser' => '1', 'addUser' => '1', 'userId' => 'kid']
        );

        $response = $this->console($api, ['removeUser' => '1', 'addUser' => '1', 'userId' => 'kid']);

        $this->assertSame(303, $response->getStatusCode());
    }

    public function testTheConsoleNeverAsksTheApiForAButtonItDoesNotList(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->never())->method('perform');

        $response = $this->console($api, ['grantMinutes' => '1', 'userId' => 'kid']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('No recognized command in request body', (string) $response->getBody());
    }

    public function testARefusalByTheApiIsA400OnTheConsole(): void
    {
        foreach ([new UnknownAction('addUser'), new ActionForbidden('addUser')] as $refusal) {
            $api = $this->createStub(ParentApi::class);
            $api->method('perform')->willThrowException($refusal);

            $response = $this->console($api, ['addUser' => '1', 'userId' => 'kid']);

            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('No recognized command in request body', (string) $response->getBody());
            $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        }
    }

    public function testTheAlertsPagePerformsItsButtonAsTheSessionParentWithTheTickedBox(): void
    {
        $api = $this->createMock(ParentApi::class);
        $api->expects($this->once())->method('perform')->with(
            $this->callback(static fn (Caller $caller): bool => !$caller->isToken()),
            'saveAlertRules',
            ['saveAlertRules' => '1', 'offlineMinutes' => '5', 'limitReached' => false]
        );

        $response = (new PostAlertsAction($api))(
            (new ServerRequest('POST', '/alerts'))->withParsedBody(['saveAlertRules' => '1', 'offlineMinutes' => '5']),
            new Response()
        );

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/alerts', $response->getHeaderLine('Location'));
    }

    public function testARefusalByTheApiIsA400OnTheAlertsPage(): void
    {
        foreach ([new UnknownAction('acknowledgeAlert'), new ActionForbidden('acknowledgeAlert')] as $refusal) {
            $api = $this->createStub(ParentApi::class);
            $api->method('perform')->willThrowException($refusal);

            $response = (new PostAlertsAction($api))(
                (new ServerRequest('POST', '/alerts'))->withParsedBody(['acknowledgeAlert' => '1', 'alertId' => '1']),
                new Response()
            );

            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('Unknown action.', (string) $response->getBody());
        }
    }

    public function testTheConsoleButtonsNameTheFirstButtonOfTheBodyInTheirOrder(): void
    {
        $this->assertSame('addUser', ConsoleButtons::firstOf(['removeUser' => '1', 'addUser' => '1']));
        $this->expectException(\InvalidArgumentException::class);
        ConsoleButtons::firstOf(['grantMinutes' => '1']);
    }

    /** @param array<string, mixed> $body */
    private function console(ParentApi $api, array $body): \Psr\Http\Message\ResponseInterface
    {
        return (new PostIndex($api))(
            (new ServerRequest('POST', '/'))->withParsedBody($body),
            new Response()
        );
    }
}
