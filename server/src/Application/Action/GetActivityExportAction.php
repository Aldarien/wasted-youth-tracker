<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Query\ActivityExport;
use Zieren\WYT\Infrastructure\Http\GeneratorStream;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;

/** P4-3.4: streams the activity history as CSV. */
final class GetActivityExportAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $child = $query['user'] ?? null;
        $parentId = $request->getAttribute(RequireParentSession::PARENT_ID_ATTRIBUTE);
        // The page casts `days` itself ("abc" and "0" are 1 day) where the API reads garbage as absent; the
        // value is parsed here and handed over, only a missing one is left to the API's default.
        $export = $this->api->exportActivity(
            is_string($child) ? $child : null,
            isset($query['days']) ? (int) $query['days'] : null,
            is_int($parentId) ? $parentId : null
        );

        return $export === null ? $response->withStatus(404) : self::download($response, $export);
    }

    /** The export as a file download, also the way the parent API sends it. */
    public static function download(ResponseInterface $response, ActivityExport $export): ResponseInterface
    {
        return $response
            ->withBody(new GeneratorStream($export->lines))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $export->fileName . '"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
