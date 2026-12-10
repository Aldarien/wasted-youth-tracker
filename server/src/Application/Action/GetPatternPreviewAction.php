<?php

namespace Zieren\WYT\Application\Action;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\WindowTitleSearchRepositoryInterface;

/**
 * GET /patterns/preview: the piece of an activity's box that shows what a pattern would catch.
 * Takes either the builder's choices (mode, words, whole) or a typed pattern (regex).
 */
final class GetPatternPreviewAction
{
    private const DAYS = 30;
    private const LISTED = 20;

    public function __construct(
        private readonly Twig $view,
        private readonly Clock $clock,
        private readonly WindowTitleSearchRepositoryInterface $titles
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $text = static fn (string $key): string => is_string($query[$key] ?? null) ? $query[$key] : '';

        try {
            $pattern = isset($query['mode'])
                ? WindowTitlePattern::fromWords($text('mode'), $text('words'), isset($query['whole']))
                : new WindowTitlePattern($text('regex'));
            $found = $this->titles->searchTitles(
                $pattern->value,
                $this->clock->now()->modify('-' . self::DAYS . ' days'),
                self::LISTED
            );
        } catch (InvalidArgumentException $e) {
            $response->getBody()->write($e->getMessage());
            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        return $this->view->render(
            $response->withHeader('Cache-Control', 'no-store'),
            'pattern-preview.twig',
            ['pattern' => $pattern->value, 'days' => self::DAYS] + $found
        );
    }
}
