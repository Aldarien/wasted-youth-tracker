<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Query\PatternPreviewQuery;

/** GET /patterns/preview: the piece of an activity's box that shows what a pattern would catch. */
final class GetPatternPreviewAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly PatternPreviewQuery $patterns
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $preview = $this->patterns->preview($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            $response->getBody()->write($e->getMessage());
            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        return $this->view->render(
            $response->withHeader('Cache-Control', 'no-store'),
            'pattern-preview.twig',
            $preview
        );
    }
}
