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

    public function testAnActivityIsEditedInABoxOfItsOwnAndTheSwitchesStayOnTheCard(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->request($app, 'POST', '/', ['addClass' => '1', 'className' => 'Games']);
        $this->request($app, 'POST', '/', ['addClass' => '1', 'className' => 'Empty']);
        $ids = [];
        foreach ($app->getContainer()?->get(ClassRepositoryInterface::class)->findAll() as $class) {
            $ids[$class->name] = $class->id;
        }
        $games = (string) $ids['Games'];
        $this->request($app, 'POST', '/', ['addClassification' => '1', 'classId' => $games, 'priority' => '5', 'regex' => 'minecraft']);
        $this->request($app, 'POST', '/', ['addSiteRule' => '1', 'classId' => $games, 'site' => 'roblox.com']);

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $card = $this->card($html, 'Games');
        $this->assertStringContainsString('popovertarget="activity-' . $games . '" aria-label="Edit" title="Edit">', $card);
        $this->assertStringContainsString('1 pattern &middot; 1 site', $card);
        $start = strpos($card, 'id="activity-' . $games . '" popover');
        $this->assertNotFalse($start);
        $box = substr($card, $start, strpos($card, 'class="counts-against"') - $start);
        foreach (['value="minecraft"', 'roblox.com', 'name="addClassification"', 'name="addSiteRule"', 'name="renameClass"', 'name="removeClass"'] as $detail) {
            $this->assertStringContainsString($detail, $box);
            $this->assertStringNotContainsString($detail, substr($card, 0, $start), 'only in the box: ' . $detail);
        }
        $this->assertStringContainsString('role="switch"', substr($card, strpos($card, 'class="counts-against"')));
        $this->assertStringContainsString('nothing is counted as Empty', $this->card($html, 'Empty'));
        $this->assertStringNotContainsString('popovertarget', $this->card($html, 'Everything else'));
    }

    private function card(string $html, string $name): string
    {
        foreach (explode('<article class="app-group-card', $html) as $card) {
            if (str_contains($card, '<h4>' . $name . '</h4>')) {
                return substr($card, 0, (int) strpos($card, '</article>'));
            }
        }
        $this->fail('no card for ' . $name);
    }

    public function testABrokenPatternIsRefusedWithAReason(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $classId = $app->getContainer()?->get(\Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface::class)
            ->addClass('School');

        $response = $this->request($app, 'POST', '/', [
            'addClassification' => '1', 'classId' => (string) $classId, 'priority' => '1', 'regex' => '*alexia',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('That pattern is not valid', (string) $response->getBody());
    }
}
