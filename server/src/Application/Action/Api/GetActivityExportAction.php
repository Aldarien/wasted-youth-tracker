<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\GetActivityExportAction as ConsoleExport;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Infrastructure\Http\RequireParentToken;

/** GET /api/parent/v1/export/activity.csv?user=&days=: the activity history as CSV. */
final class GetActivityExportAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $request->getAttribute(RequireParentToken::TOKEN_ATTRIBUTE);
        assert($token instanceof ParentToken);
        $query = $request->getQueryParams();
        $child = $query['user'] ?? null;
        $days = $query['days'] ?? null;
        $export = $this->api->exportActivity(
            is_string($child) ? $child : null,
            is_string($days) ? (int) $days : null,
            $token->parentId
        );
        if ($export === null) {
            return ApiError::response($response, 404, 'not_found', 'No such child.');
        }
        return ConsoleExport::download($response, $export);
    }
}
