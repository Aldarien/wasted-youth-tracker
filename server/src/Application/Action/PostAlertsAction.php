<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Command\CommandBus;

/** POST /alerts: dismiss one or all alerts, approve a time request, or save the alert rules. Redirects back to the list. */
final class PostAlertsAction
{
    private const BUTTONS = ['acknowledgeAlert', 'approveTimeRequest', 'acknowledgeAllAlerts', 'saveAlertRules'];

    public function __construct(private readonly CommandBus $commandBus, private readonly ActionCatalogue $catalogue)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $button = null;
        foreach (self::BUTTONS as $candidate) {
            if (isset($body[$candidate])) {
                $button = $candidate;
                break;
            }
        }
        if ($button === null) {
            return $this->bad($response, 'Unknown action.');
        }
        // A checkbox is sent only when ticked.
        $body['limitReached'] = isset($body['limitReached']);
        try {
            $this->commandBus->dispatch($this->catalogue->build($button, $body));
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
