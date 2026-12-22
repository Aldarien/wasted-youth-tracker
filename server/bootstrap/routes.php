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
use Zieren\WYT\Application\Action\PostDeviceAction;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Action\PostRxAction;
use Zieren\WYT\Application\Action\GetReadinessAction;
use Zieren\WYT\Application\Action\V1\EnrollAction;
use Zieren\WYT\Application\Action\V1\GetConfigV1Action;
use Zieren\WYT\Application\Action\V1\PostRxV1Action;
use Zieren\WYT\Infrastructure\Config\AuthMode;
use Zieren\WYT\Infrastructure\Http\DeviceAuthMiddleware;
use Zieren\WYT\Infrastructure\Http\CsrfMiddleware;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;
use Zieren\WYT\Infrastructure\Http\RequireParentToken;

return static function (App $app) {
    $app->get('/health', static function ($request, $response) {
        $response->getBody()->write('{"status":"ok"}');
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(200);
    });
    $app->get('/ready', GetReadinessAction::class);
    // P5-1: Prometheus scrape endpoint; bearer token (METRICS_TOKEN), 404 when it is unset.
    $app->get('/metrics', \Zieren\WYT\Application\Action\GetMetricsAction::class);
    // AUTH_MODE=session protects the admin UI with a parent login; proxy (default) leaves it to
    // the reverse proxy and registers no auth routes. Client endpoints are never session-protected.
    $sessionAuth = $app->getContainer()->get(AuthMode::class) === AuthMode::Session;
    // CSRF guards the browser form routes only (added first so the session check runs outside it).
    $csrf = static fn ($route) => $route->add(CsrfMiddleware::class);
    // AlertBanner forgets its alerts at the start of each page request (it is the Twig global of the banner).
    $adminRoute = static fn ($route) => ($sessionAuth ? $route->add(RequireParentSession::class) : $route)
        ->add(\Zieren\WYT\Infrastructure\Http\AlertBanner::class);
    $adminRoute($csrf($app->get('/', GetIndex::class)));
    $adminRoute($csrf($app->get('/children/{id}', \Zieren\WYT\Application\Action\GetChildAction::class)));
    $adminRoute($csrf($app->post('/', PostIndex::class)));
    // The forms on a child's page have no action, so the browser posts them to the page itself.
    $adminRoute($csrf($app->post('/children/{id}', PostIndex::class)));
    $adminRoute($csrf($app->post('/devices', PostDeviceAction::class)));
    // P3-12.6: the one-time code that lets a device's Windows client be uninstalled.
    $adminRoute($csrf($app->post(
        '/devices/{id}/uninstall-code',
        \Zieren\WYT\Application\Action\PostDeviceUninstallCodeAction::class
    )));
    // What a window-title pattern would catch, for the builder (read-only).
    $adminRoute($app->get('/patterns/preview', \Zieren\WYT\Application\Action\GetPatternPreviewAction::class));
    $adminRoute($app->get('/patterns/check', \Zieren\WYT\Application\Action\GetPatternCheckAction::class));
    // P4-3 charts and CSV export, P4-5 rule suggestions (read-only pages; rules post to "/").
    $adminRoute($app->get('/charts', \Zieren\WYT\Application\Action\GetChartsAction::class));
    $adminRoute($app->get('/export/activity.csv', \Zieren\WYT\Application\Action\GetActivityExportAction::class));
    $adminRoute($csrf($app->get('/suggestions', \Zieren\WYT\Application\Action\GetSuggestionsAction::class)));
    $adminRoute($app->get('/report', \Zieren\WYT\Application\Action\GetReportAction::class));
    $adminRoute($csrf($app->get('/alerts', \Zieren\WYT\Application\Action\GetAlertsAction::class)));
    // What the open alerts look like now, polled by the pages (toasts.js). CSRF: the list has forms.
    $adminRoute($csrf($app->get('/alerts/live', \Zieren\WYT\Application\Action\GetAlertsLiveAction::class)));
    $adminRoute($csrf($app->post('/alerts', \Zieren\WYT\Application\Action\PostAlertsAction::class)));
    // Windows installer from CLIENT_MSI_DIR (no CSRF: a read-only GET that changes nothing).
    $adminRoute($app->get('/downloads/windows-client', \Zieren\WYT\Application\Action\GetClientDownloadAction::class));
    $app->get('/config', GetConfigAction::class);
    $app->post('/rx', PostRxAction::class);
    if ($sessionAuth) {
        $csrf($app->get('/login', GetLoginAction::class));
        $csrf($app->post('/login', PostLoginAction::class));
        $csrf($app->post('/logout', PostLogoutAction::class));
        $csrf($app->get('/setup', GetSetupAction::class));
        $csrf($app->post('/setup', PostSetupAction::class));
        // Access tokens for the parent API (they belong to a parent login).
        $adminRoute($csrf($app->get('/tokens', \Zieren\WYT\Application\Action\GetTokensAction::class)));
        $adminRoute($csrf($app->post('/tokens', \Zieren\WYT\Application\Action\PostTokensAction::class . ':create')));
        $adminRoute($csrf($app->post(
            '/tokens/{id}/revoke',
            \Zieren\WYT\Application\Action\PostTokensAction::class . ':revoke'
        )));
    }

    // Parent API, authenticated by access token only (no session, no CSRF). Tokens belong to a
    // parent login, so the API exists only with AUTH_MODE=session.
    if ($sessionAuth) {
        $app->group('/api/parent/v1', static function (RouteCollectorProxy $api) {
            $api->get('/token', \Zieren\WYT\Application\Action\Api\GetTokenAction::class);
            $api->get('/overview', \Zieren\WYT\Application\Action\Api\GetOverviewAction::class);
            $api->get('/setup', \Zieren\WYT\Application\Action\Api\GetSetupProgressAction::class);
            $api->get('/children/{id}', \Zieren\WYT\Application\Action\Api\GetChildAction::class);
            $api->get('/activity', \Zieren\WYT\Application\Action\Api\GetActivityAction::class);
            $api->get('/activities', \Zieren\WYT\Application\Action\Api\GetActivitiesAction::class);
            $api->get('/settings', \Zieren\WYT\Application\Action\Api\GetSettingsAction::class);
            $api->get('/devices', \Zieren\WYT\Application\Action\Api\GetDevicesAction::class);
            $api->get('/alerts', \Zieren\WYT\Application\Action\Api\GetAlertsAction::class);
            $api->get('/trends', \Zieren\WYT\Application\Action\Api\GetTrendsAction::class);
            $api->get('/report', \Zieren\WYT\Application\Action\Api\GetReportAction::class);
            $api->get('/suggestions', \Zieren\WYT\Application\Action\Api\GetSuggestionsAction::class);
            $api->get('/audit', \Zieren\WYT\Application\Action\Api\GetAuditAction::class);
            $api->get('/patterns/preview', \Zieren\WYT\Application\Action\Api\GetPatternPreviewAction::class);
            $api->get('/patterns/check', \Zieren\WYT\Application\Action\Api\GetPatternCheckAction::class);
            $api->get('/export/activity.csv', \Zieren\WYT\Application\Action\Api\GetActivityExportAction::class);
            $api->get('/actions', \Zieren\WYT\Application\Action\Api\GetActionsAction::class);
            $api->post('/actions/{name}', \Zieren\WYT\Application\Action\Api\PostActionAction::class);
        })->add(RequireParentToken::class);
    }

    // Client API v1, see docs/api/v1.md. /enroll authenticates itself (token + proof of
    // possession); everything else needs a signed request from an enrolled device.
    $app->group('/v1', static function (RouteCollectorProxy $v1) {
        $v1->post('/enroll', EnrollAction::class);
        $v1->get('/config', GetConfigV1Action::class)->add(DeviceAuthMiddleware::class);
        $v1->post('/rx', PostRxV1Action::class)->add(DeviceAuthMiddleware::class);
        $v1->get('/client-package', \Zieren\WYT\Application\Action\V1\GetClientPackageV1Action::class)
            ->add(DeviceAuthMiddleware::class);
        $v1->post('/uninstall', \Zieren\WYT\Application\Action\V1\PostUninstallV1Action::class)
            ->add(DeviceAuthMiddleware::class);
        $v1->post('/time-request', \Zieren\WYT\Application\Action\V1\PostTimeRequestV1Action::class)
            ->add(DeviceAuthMiddleware::class);
    });
};
