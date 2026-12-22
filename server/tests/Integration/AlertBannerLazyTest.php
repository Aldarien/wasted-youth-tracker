<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;

/** Twig is built for pages that have no banner too: that must not build the parent API. */
final class AlertBannerLazyTest extends PageTestCase
{
    public function testTheLoginPageAndABareTwigDoNotBuildTheApi(): void
    {
        $built = 0;
        $container = $this->app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set(ParentApi::class, \DI\factory(static function () use (&$built): ParentApi {
            $built++;
            throw new \LogicException('the API must not be built here');
        }));
        $this->session->logout();

        $container->get(Twig::class);
        $login = $this->request($this->app, 'GET', '/login');

        $this->assertSame(200, $login->getStatusCode());
        $this->assertSame(0, $built);
    }
}
