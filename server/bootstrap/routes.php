<?php

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use Zieren\WYT\Application\Action\GetConfigAction;
use Zieren\WYT\Application\Action\GetIndex;
use Zieren\WYT\Application\Action\GetLoginAction;
use Zieren\WYT\Application\Action\GetSetupAction;
use Zieren\WYT\Application\Action\PostLoginAction;
use Zieren\WYT\Application\Action\PostSetupAction;
use Zieren\WYT\Application\Action\PostLogoutAction;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Action\PostRxAction;
use Zieren\WYT\Application\Action\GetReadinessAction;
use Zieren\WYT\Application\Action\V1\EnrollAction;
use Zieren\WYT\Application\Action\V1\GetConfigV1Action;
use Zieren\WYT\Application\Action\V1\PostRxV1Action;
use Zieren\WYT\Infrastructure\Config\AuthMode;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;

return static function (App $app) {
    $app->get('/health', static function ($request, $response) {
        $response->getBody()->write('{"status":"ok"}');
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(200);
    });
    $app->get('/ready', GetReadinessAction::class);
    // AUTH_MODE=session protects the admin UI with a parent login; proxy (default) leaves it to
    // the reverse proxy and registers no auth routes. Client endpoints are never session-protected.
    $sessionAuth = $app->getContainer()->get(AuthMode::class) === AuthMode::Session;
    $adminRoute = static fn ($route) => $sessionAuth ? $route->add(RequireParentSession::class) : $route;
    $adminRoute($app->get('/', GetIndex::class));
    $adminRoute($app->post('/', PostIndex::class));
    $app->get('/config', GetConfigAction::class);
    $app->post('/rx', PostRxAction::class);
    if ($sessionAuth) {
        $app->get('/login', GetLoginAction::class);
        $app->post('/login', PostLoginAction::class);
        $app->post('/logout', PostLogoutAction::class);
        $app->get('/setup', GetSetupAction::class);
        $app->post('/setup', PostSetupAction::class);
    }

    // Client API v1, see docs/api/v1.md. /enroll authenticates itself (token + proof of
    // possession); everything else needs a signed request from an enrolled device.
    $app->group('/v1', static function (RouteCollectorProxy $v1) {
        $v1->post('/enroll', EnrollAction::class);
        $v1->get('/config', GetConfigV1Action::class)->add(DeviceAuthMiddleware::class);
        $v1->post('/rx', PostRxV1Action::class)->add(DeviceAuthMiddleware::class);
    });
};
