<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Query\ActivityHistoryService;

/**
 * GET /children/{id}: everything about one child on one page (status, time limits, block and
 * allow lists, what happens at the end of the time, Windows accounts, settings).
 */
final class GetChildAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly GetIndex $index,
        private readonly ActivityHistoryService $history
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, string $id): ResponseInterface
    {
        $variables = $this->index->variables();
        $child = null;
        foreach ($variables['users'] as $user) {
            if ($user->id === $id) {
                $child = $user;
            }
        }
        if ($child === null) {
            $response->getBody()->write('No such child.');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $scope = null;
        foreach ($variables['accessScopes'] as $candidate) {
            if ($candidate['id'] === $id) {
                $scope = $candidate;
            }
        }
        $accounts = [];
        foreach ($variables['devices'] as $device) {
            foreach ($device['accounts'] as $account) {
                if (($account['childId'] ?? null) === $id) {
                    $accounts[] = $account + ['deviceName' => $device['name']];
                }
            }
        }
        return $this->view->render($response, 'child.twig', $variables + [
            'child' => $child,
            'scope' => $scope,
            'childAccounts' => $accounts,
            'history' => $this->history->page($id, (int) ($request->getQueryParams()['history'] ?? 1)),
        ]);
    }
}
