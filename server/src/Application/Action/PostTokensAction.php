<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\CreateParentTokenCommand;
use Zieren\WYT\Application\Command\RevokeParentTokenCommand;
use Zieren\WYT\Application\Service\IssuedParentTokens;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;

/**
 * The forms of the access token page. A new secret is rendered directly in the response (no
 * redirect, nothing stored), so it is shown exactly once.
 */
final class PostTokensAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly CommandBus $commandBus,
        private readonly IssuedParentTokens $issued
    ) {
    }

    /** POST /tokens */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $name = is_string($body['tokenName'] ?? null) ? $body['tokenName'] : '';
        $level = TokenLevel::tryFrom(is_string($body['tokenLevel'] ?? null) ? $body['tokenLevel'] : '');
        // Anything that is not a number becomes 0, which the service refuses like any other lifetime.
        $days = (int) filter_var($body['tokenDays'] ?? null, FILTER_VALIDATE_INT);

        if ($level === null) {
            return $this->bad($response, 'Choose a level.');
        }
        try {
            $this->commandBus->dispatch(new CreateParentTokenCommand(
                $name,
                $level,
                $days,
                (int) $request->getAttribute(RequireParentSession::PARENT_ID_ATTRIBUTE)
            ));
        } catch (InvalidArgumentException $exception) {
            return $this->bad($response, $exception->getMessage());
        }

        $secret = $this->issued->take();
        if ($secret === null) {
            return $response->withStatus(500);
        }
        return $this->view->render($response, 'token-created.twig', [
            'secret' => $secret,
            'tokenName' => trim($name),
        ])
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** POST /tokens/{id}/revoke */
    public function revoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $id = RouteContext::fromRequest($request)->getRoute()?->getArgument('id');
        if (!is_string($id) || preg_match('/^[0-9]{1,10}$/', $id) !== 1) {
            return $response->withStatus(404);
        }
        $this->commandBus->dispatch(new RevokeParentTokenCommand((int) $id));
        return $response->withStatus(303)->withHeader('Location', '/tokens');
    }

    private function bad(ResponseInterface $response, string $message): ResponseInterface
    {
        return $response->withStatus(400)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withBody(Stream::create($message));
    }
}
