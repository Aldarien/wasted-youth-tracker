<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\CreateFirstParentCommand;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Exception\ParentAlreadyExistsException;
use Zieren\WYT\Domain\Exception\SetupAlreadyCompletedException;

final class PostSetupAction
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
        $confirm = is_string($body['passwordConfirm'] ?? null) ? $body['passwordConfirm'] : '';

        try {
            if ($password !== $confirm) {
                throw new InvalidArgumentException('The two passwords do not match.');
            }
            $this->commandBus->dispatch(new CreateFirstParentCommand($username, $password));
        } catch (SetupAlreadyCompletedException | ParentAlreadyExistsException) {
            return $response->withStatus(404);
        } catch (InvalidArgumentException $exception) {
            return $this->view->render($response->withStatus(422), 'setup.twig', [
                'error' => $exception->getMessage(),
                'username' => $username,
            ])->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        return $response->withHeader('Location', '/')->withStatus(303);
    }
}
