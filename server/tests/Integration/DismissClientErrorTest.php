<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** A client error can be dismissed from the console; a different error shows again. */
final class DismissClientErrorTest extends WebTestCase
{
    public function testDismissingHidesTheErrorUntilAnotherOneArrives(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $app->getContainer();
        $container?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $users = $container?->get(UserRepositoryInterface::class);
        $users->updateLastError('kevin', 'server unreachable: first');

        $html = (string) $this->request($app, 'GET', '/')->getBody();
        $this->assertStringContainsString('server unreachable: first', $html);
        $this->assertStringContainsString('name="dismissClientError"', $html);

        $status = $this->request($app, 'POST', '/', ['dismissClientError' => '1', 'userId' => 'kevin'])->getStatusCode();
        $this->assertSame(303, $status);
        $this->assertStringNotContainsString('server unreachable', (string) $this->request($app, 'GET', '/')->getBody());
        $this->assertStringNotContainsString('server unreachable', (string) $this->request($app, 'GET', '/children/kevin')->getBody());

        $users->updateLastError('kevin', 'disk full: different');
        $this->assertStringContainsString('disk full: different', (string) $this->request($app, 'GET', '/')->getBody());
    }

    public function testALockedLimitLineCanBeDismissedToo(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $app->getContainer();
        $container?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $limit = $container?->get(LimitRepositoryInterface::class)->findByUser('kevin')[0];
        $container?->get(LimitManagementServiceInterface::class)->setLimitConfig('kevin', $limit->id, 'locked', '1');

        $html = (string) $this->request($app, 'GET', '/')->getBody();
        $this->assertStringContainsString('limit is locked', $html);
        $this->assertMatchesRegularExpression('#attention-locked attention-row" data-dismiss-key="kevin\|limit Total".*?class="attention-dismiss"#s', $html);
    }

    public function testAssetsCarryAVersionSoANewReleaseIsNotServedFromTheCache(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->assertMatchesRegularExpression(
            '#/assets/css/wasted\.css\?v=[0-9a-f]{10}"#',
            (string) $this->request($app, 'GET', '/')->getBody()
        );
    }
}
