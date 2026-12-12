<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Command\ConsoleButtons;

class PostIndex
{
    public function __construct(
        private readonly ParentApi $api
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        try {
            // Only the console's own buttons: the catalogue holds more (grantMinutes) than this page offers.
            $this->api->perform(Caller::parent(), ConsoleButtons::firstOf($body), $body);
        } catch (InvalidArgumentException $e) {
            $response->getBody()->write($e->getMessage()); // says why, instead of a bare 400
            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        } catch (UnknownAction | ActionForbidden) {
            // RuntimeExceptions, so not caught above: still the 400 of an unknown button, never a 500.
            $response->getBody()->write('No recognized command in request body');
            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        return $response->withHeader('Location', $this->backTo($request))->withStatus(303);
    }

    /** A form on a child's page returns to that page; everything else returns to the console. */
    private function backTo(ServerRequestInterface $request): string
    {
        $body = $request->getParsedBody();
        if (is_array($body) && isset($body['removeUser'])) {
            return '/'; // the child's page is gone
        }
        if (is_array($body) && isset($body['renameUser']) && is_string($body['newName'] ?? null)) {
            return '/children/' . rawurlencode(trim($body['newName'])); // the page moved with the name
        }
        $path = parse_url($request->getHeaderLine('Referer'), PHP_URL_PATH);
        return is_string($path) && preg_match('#^/children/[^/?\#]+$#', $path) === 1 ? $path : '/';
    }
}
