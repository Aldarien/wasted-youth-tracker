<?php

namespace Zieren\WYT\Application\Action\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\V1\ApiError;
use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\SettingForbidden;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Exception\DomainException;
use Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException;
use Zieren\WYT\Infrastructure\Http\RequireParentToken;

/**
 * POST /api/parent/v1/actions/{name}: runs the console action of that name, as the token's level
 * allows. Any failure not named here is a server fault and stays a 500.
 */
final class PostActionAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, string $name): ResponseInterface
    {
        $token = $request->getAttribute(RequireParentToken::TOKEN_ATTRIBUTE);
        assert($token instanceof ParentToken);
        $input = self::jsonObject($request);
        if ($input === null) {
            return ApiError::response($response, 400, 'invalid_request', 'Send a JSON object as the request body.');
        }
        try {
            $this->api->perform(Caller::token($token->level), $name, $input);
        } catch (UnknownAction) {
            return ApiError::response($response, 404, 'not_found', 'Unknown action.');
        } catch (SettingForbidden) {
            // The key is the caller's own input; it is not repeated.
            return ApiError::response($response, 403, 'forbidden', 'That setting cannot be changed with a token.');
        } catch (ActionForbidden) {
            return ApiError::response($response, 403, 'forbidden', 'This token may not run that action.');
        } catch (LimitNotOwnedByUserException) {
            return ApiError::response($response, 404, 'not_found', 'No such time limit.');
        } catch (\InvalidArgumentException | DomainException $e) {
            // The app's own sentences; they may name the field that is wrong.
            return ApiError::response($response, 400, 'invalid_request', $e->getMessage());
        }
        return JsonResponse::ok($response, ['status' => 'done']);
    }

    /**
     * The body as a JSON object, or null when it is anything else. The body parsing middleware cannot
     * tell {} from [] (both are an empty array), so the text is read for that one distinction.
     *
     * @return array<string, mixed>|null
     */
    private static function jsonObject(ServerRequestInterface $request): ?array
    {
        $mediaType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($mediaType !== 'application/json' || !is_array($request->getParsedBody())) {
            return null; // the middleware found no object or list, or this is not JSON
        }
        $object = json_decode((string) $request->getBody());
        return $object instanceof \stdClass ? $request->getParsedBody() : null;
    }
}
