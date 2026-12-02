<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;

/** POST /alerts: dismiss one or all alerts, or save the alert rules. Redirects back to the list. */
final class PostAlertsAction
{
    public function __construct(private readonly CommandBus $commandBus)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        try {
            if (isset($body['acknowledgeAlert'])) {
                $id = filter_var($body['alertId'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false) {
                    return $this->bad($response, 'alertId must be a number.');
                }
                $this->commandBus->dispatch(new AcknowledgeAlertCommand($id));
            } elseif (isset($body['approveTimeRequest'])) {
                $id = filter_var($body['alertId'] ?? null, FILTER_VALIDATE_INT);
                $minutes = filter_var($body['minutes'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $minutes === false) {
                    return $this->bad($response, 'alertId and minutes must be numbers.');
                }
                $this->commandBus->dispatch(new ApproveTimeRequestCommand($id, $minutes));
            } elseif (isset($body['acknowledgeAllAlerts'])) {
                $this->commandBus->dispatch(new AcknowledgeAlertCommand(null));
            } elseif (isset($body['saveAlertRules'])) {
                $offline = filter_var($body['offlineMinutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10080]]);
                $unclassified = filter_var($body['unclassifiedMinutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1440]]);
                if ($offline === false || $unclassified === false) {
                    return $this->bad($response, 'Minutes must be whole numbers within range.');
                }
                $this->commandBus->dispatch(new SetAlertRulesCommand(isset($body['limitReached']), $offline, $unclassified));
            } else {
                return $this->bad($response, 'Unknown action.');
            }
        } catch (\InvalidArgumentException $e) {
            return $this->bad($response, $e->getMessage());
        }
        return $response->withStatus(303)->withHeader('Location', '/alerts');
    }

    private function bad(ResponseInterface $response, string $message): ResponseInterface
    {
        $response->getBody()->write(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
