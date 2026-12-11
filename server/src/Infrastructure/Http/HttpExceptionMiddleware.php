<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Zieren\WYT\Application\Action\V1\ApiError;

/**
 * Answers Slim's client errors (no such route, wrong method) with their own status. They are not
 * failures of the application, so they must not reach the 500 fallback in public/index.php.
 * Under the two APIs the body is their JSON error shape (docs/api/v1.md); elsewhere plain text.
 * Runs innermost, so logging, metrics and security headers see an ordinary response.
 */
final class HttpExceptionMiddleware implements MiddlewareInterface
{
    private const CLIENT_API_PREFIX = '/v1/';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (HttpException $exception) {
            $status = $exception->getCode();
            if ($status < 400 || $status >= 500) {
                throw $exception;
            }
            $response = new Response($status);
            if ($exception instanceof HttpMethodNotAllowedException) {
                $response = $response->withHeader('Allow', implode(', ', $exception->getAllowedMethods()));
            }
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, RequireParentToken::PATH_PREFIX) || str_starts_with($path, self::CLIENT_API_PREFIX)) {
                // "Not Found" becomes not_found, "Method Not Allowed" becomes method_not_allowed.
                $code = str_replace(' ', '_', strtolower($response->getReasonPhrase()));
                return ApiError::response($response, $status, $code, $exception->getMessage());
            }
            $response->getBody()->write($exception->getMessage());
            return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
    }
}
