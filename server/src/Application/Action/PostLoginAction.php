<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\LoginCommand;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Exception\InvalidCredentialsException;

final class PostLoginAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly CommandBus $commandBus,
        private readonly ParentSessionInterface $session
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->session->start($request);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        try {
            if ($username === '' || $password === '') {
                throw new InvalidCredentialsException();
            }
            $this->commandBus->dispatch(new LoginCommand($username, $password));
        } catch (InvalidCredentialsException) {
            // One message for every failure so usernames cannot be probed.
            return $this->view->render($response->withStatus(401), 'login.twig', [
                'error' => true,
                'username' => $username,
            ])->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        return $response->withHeader('Location', '/')->withStatus(303);
    }
}
