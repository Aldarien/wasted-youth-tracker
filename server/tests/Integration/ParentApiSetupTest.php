<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /setup: the raw facts the first-run wizard of the console needs. */
final class ParentApiSetupTest extends ParentApiTestCase
{
    public function testFreshInstallHasNoFirstChild(): void
    {
        $this->assertSame(['first_child' => null], $this->get('/setup'));
    }

    public function testTheFirstChildHasItsTotalLimitAndNoMinutesYet(): void
    {
        $this->addChild('ana');
        $total = (int) $this->service(UserRepositoryInterface::class)->findById('ana')?->totalLimitId;

        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => $total, 'daily_minutes' => null]],
            $this->get('/setup')
        );
    }

    public function testTheDailyMinutesOfTheTotalLimitOfTheFirstChildOnly(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $users = $this->service(UserRepositoryInterface::class);
        $limits = $this->service(LimitManagementServiceInterface::class);
        $limits->setLimitConfig('ben', (int) $users->findById('ben')?->totalLimitId, 'minutes_day', '90');
        $ana = (int) $users->findById('ana')?->totalLimitId;

        $this->assertNull($this->get('/setup')['first_child']['daily_minutes']);

        $limits->setLimitConfig('ana', $ana, 'minutes_day', '0');

        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => $ana, 'daily_minutes' => 0]],
            $this->get('/setup')
        );
    }

    public function testReadTokenIsEnoughAndNoTokenIsRefused(): void
    {
        $this->assertSame(200, $this->apiGet($this->app, '/setup', $this->secret)->getStatusCode());

        $this->assertSame(401, $this->request($this->app, 'GET', '/api/parent/v1/setup')->getStatusCode());
    }
}
