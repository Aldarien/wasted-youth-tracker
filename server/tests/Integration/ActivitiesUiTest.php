<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** The Activities panel: each limit an activity counts against is a switch that shows its state. */
final class ActivitiesUiTest extends WebTestCase
{
    public function testCountsAgainstSwitchesShowAndChangeTheirState(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $app->getContainer();
        $container?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->request($app, 'POST', '/', ['addClass' => '1', 'className' => 'Games']);
        $this->request($app, 'POST', '/', ['addLimit' => '1', 'userId' => 'kevin', 'limitName' => 'Play']);
        $classId = 0;
        foreach ($container?->get(ClassRepositoryInterface::class)->findAll() as $class) {
            if ($class->name === 'Games') {
                $classId = $class->id;
            }
        }
        $this->assertGreaterThan(1, $classId);
        $playId = 0;
        foreach ($container?->get(LimitRepositoryInterface::class)->findByUser('kevin') as $limit) {
            if ($limit->name === 'Play') {
                $playId = $limit->id;
            }
        }
        $this->assertGreaterThan(0, $playId);
        $count = static fn (string $html, string $name): int => substr_count($html, 'name="' . $name . '" value="1" role="switch"');
        $get = fn (): string => (string) $this->request($app, 'GET', '/')->getBody();

        $html = $get();
        $this->assertStringContainsString('kevin &middot; Play', $html);
        $this->assertSame(1, substr_count($html, 'aria-disabled="true"'), 'only Everything else is locked to the Total');
        $off = $count($html, 'addMapping');
        $on = $count($html, 'removeMapping');

        $total = (int) $container?->get(UserRepositoryInterface::class)->findById('kevin')?->totalLimitId;
        $this->assertGreaterThan(0, $total);
        $this->request($app, 'POST', '/', ['removeMapping' => '1', 'classId' => (string) $classId, 'limitId' => (string) $total]);
        $html = $get();
        $this->assertSame($on - 1, $count($html, 'removeMapping'), 'Games stopped counting against the Total');
        $this->request($app, 'POST', '/', ['addMapping' => '1', 'classId' => (string) $classId, 'limitId' => (string) $total]);
        $this->assertSame($on, $count($get(), 'removeMapping'), 'and it can be put back');

        $this->request($app, 'POST', '/', ['addMapping' => '1', 'classId' => (string) $classId, 'limitId' => (string) $playId]);
        $html = $get();
        $this->assertSame($on + 1, $count($html, 'removeMapping'), 'one switch went on');
        $this->assertSame($off - 1, $count($html, 'addMapping'));
        $this->assertMatchesRegularExpression('#name="removeMapping" value="1" role="switch"\s+aria-checked="true"#', $html);

        $this->request($app, 'POST', '/', ['removeMapping' => '1', 'classId' => (string) $classId, 'limitId' => (string) $playId]);
        $html = $get();
        $this->assertSame($on, $count($html, 'removeMapping'), 'and off again');
        $this->assertMatchesRegularExpression('#name="addMapping" value="1" role="switch"\s+aria-checked="false"#', $html);
    }
}