<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** A parent gives a child daily minutes for one activity, through that activity's own limit. */
final class ActivityMinutesTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->service(UserManagementServiceInterface::class)->addUser('kevin');
    }

    public function testANumberCreatesTheOwnLimit(): void
    {
        $games = $this->addClass('Games');

        $response = $this->post('kevin', $games, '60');

        $this->assertSame(303, $response->getStatusCode());
        $own = $this->limitsNamed('kevin', 'Games');
        $this->assertCount(1, $own);
        $this->assertSame('60', $this->config($own[0])['minutes_day']);
        $counted = $this->service(ClassLimitMappingRepositoryInterface::class)->findLimitIdsByClassAndUser($games, 'kevin');
        $this->assertContains($own[0], $counted);
        $this->assertContains($this->totalOf('kevin'), $counted, 'still counts against the Total');
    }

    public function testANumberUpdatesTheOwnLimit(): void
    {
        $games = $this->addClass('Games');

        $this->post('kevin', $games, '30');
        $this->post('kevin', $games, '0');

        $own = $this->limitsNamed('kevin', 'Games');
        $this->assertCount(1, $own);
        $this->assertSame('0', $this->config($own[0])['minutes_day']);
    }

    public function testANumberAdoptsALimitWithTheActivityName(): void
    {
        $games = $this->addClass('Games');
        $existing = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');

        $this->post('kevin', $games, '45');

        $this->assertSame([$existing], $this->limitsNamed('kevin', 'Games'));
        $this->assertSame('45', $this->config($existing)['minutes_day']);
        $this->assertContains($existing, $this->service(ClassLimitMappingRepositoryInterface::class)->findLimitIdsByClass($games));
    }

    public function testEmptyWithoutAnOwnLimitChangesNothing(): void
    {
        $games = $this->addClass('Games');
        $before = $this->limitCount('kevin');

        $response = $this->post('kevin', $games, '');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame($before, $this->limitCount('kevin'));
    }

    public function testEmptyRemovesAnOwnLimitThatHasOnlyDailyMinutes(): void
    {
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '60');

        $response = $this->post('kevin', $games, '');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame([], $this->limitsNamed('kevin', 'Games'));
    }

    public function testEmptyIsRefusedWhenTheLimitCountsAnotherActivity(): void
    {
        $games = $this->addClass('Games');
        $chat = $this->addClass('Chat');
        $this->post('kevin', $games, '60');
        $own = $this->limitsNamed('kevin', 'Games')[0];
        $this->service(MappingManagementServiceInterface::class)->addMapping($chat, $own);

        $response = $this->post('kevin', $games, '');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString("edit it on the child's page", (string) $response->getBody());
        $this->assertSame([$own], $this->limitsNamed('kevin', 'Games'));
        $this->assertSame('60', $this->config($own)['minutes_day']);
    }

    public function testEmptyIsRefusedWhenTheLimitHasOtherSettings(): void
    {
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '60');
        $own = $this->limitsNamed('kevin', 'Games')[0];
        $this->service(LimitManagementServiceInterface::class)->setLimitConfig('kevin', $own, 'times', '16:00-18:00');

        $response = $this->post('kevin', $games, '');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString("edit it on the child's page", (string) $response->getBody());
        $this->assertSame('60', $this->config($own)['minutes_day']);
        $this->assertSame('16:00-18:00', $this->config($own)['times']);
    }

    public function testEmptyLeavesALimitWithoutDailyMinutes(): void
    {
        $games = $this->addClass('Games');
        $own = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $this->service(MappingManagementServiceInterface::class)->addMapping($games, $own);

        $response = $this->post('kevin', $games, '');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame([$own], $this->limitsNamed('kevin', 'Games'));
        $this->assertArrayNotHasKey('minutes_day', $this->config($own));
    }

    public function testRefusals(): void
    {
        $games = $this->addClass('Games');
        $likeTotal = $this->addClass($this->nameOfTotal('kevin'));
        $before = $this->limitCount('kevin');

        $cases = [
            'everything else' => ['kevin', Defaults::DEFAULT_CLASS_ID, '60'],
            'named like the Total' => ['kevin', $likeTotal, '60'],
            'unknown child' => ['nobody', $games, '60'],
            'unknown activity' => ['kevin', 99999, '60'],
            'negative' => ['kevin', $games, '-5'],
        ];
        foreach ($cases as $label => [$user, $class, $minutes]) {
            $response = $this->post($user, $class, $minutes);
            $this->assertSame(400, $response->getStatusCode(), $label);
            $this->assertSame($before, $this->limitCount('kevin'), $label);
        }
        $this->assertSame([], $this->service(LimitRepositoryInterface::class)->findByUser('nobody'));
    }

    public function testOnlyThatChildChanges(): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser('ana');
        $games = $this->addClass('Games');
        foreach (['kevin', 'ana'] as $child) {
            $limit = $this->service(LimitManagementServiceInterface::class)->addLimit($child, 'Games');
            $this->service(MappingManagementServiceInterface::class)->addMapping($games, $limit);
            $this->service(LimitManagementServiceInterface::class)->setLimitConfig($child, $limit, 'minutes_day', '10');
        }
        $anaLimit = $this->limitsNamed('ana', 'Games')[0];

        $this->post('kevin', $games, '25');
        $this->assertSame('10', $this->config($anaLimit)['minutes_day']);
        $this->post('kevin', $games, '');

        $this->assertSame([], $this->limitsNamed('kevin', 'Games'));
        $this->assertSame([$anaLimit], $this->limitsNamed('ana', 'Games'));
        $this->assertSame('10', $this->config($anaLimit)['minutes_day']);
    }

    public function testANonAsciiName(): void
    {
        $music = $this->addClass('Música');

        $this->assertSame(303, $this->post('kevin', $music, '20')->getStatusCode());
        $this->assertSame(303, $this->post('kevin', $music, '25')->getStatusCode());

        $own = $this->limitsNamed('kevin', 'Música');
        $this->assertCount(1, $own);
        $this->assertSame('25', $this->config($own[0])['minutes_day']);
    }

    public function testItIsAudited(): void
    {
        $games = $this->addClass('Games');

        $this->post('kevin', $games, '60');

        $rows = $this->connection->query("SELECT detail FROM audit_log WHERE action = 'SetActivityMinutesCommand'");
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('"minutes":60', $rows[0]['detail']);
    }

    public function testEachActivityCardHasABoxPerChildAndEverythingElseHasNone(): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser('ana');
        $games = $this->addClass('Games');

        $html = $this->page();

        foreach (['kevin', 'ana'] as $child) {
            $this->assertMatchesRegularExpression(
                '#<form method="post"[^>]*>(?:(?!</form>).)*name="setActivityMinutes"(?:(?!</form>).)*</form>#s',
                $html
            );
            $this->assertStringContainsString('aria-label="Daily minutes of ' . $child . ' for Games"', $html);
        }
        $this->assertSame(2, substr_count($html, 'name="setActivityMinutes"'), 'two children, one activity');
        $this->assertSame(2, substr_count($html, 'type="number" name="minutes" min="0"'));
        $this->assertSame(0, substr_count($html, 'for Everything else'));
        $this->assertMatchesRegularExpression(
            '#name="classId" value="' . $games . '">\s*<input type="hidden" name="userId" value="kevin"#',
            $html
        );
    }

    public function testTheBoxIsEmptyUntilSavedThenShowsTheMinutes(): void
    {
        $games = $this->addClass('Games');
        $box = '#<input type="number" name="minutes" min="0" value="([^"]*)"[^>]*aria-label="Daily minutes of kevin for Games"#';

        $this->assertSame(1, preg_match($box, $this->page(), $before));
        $this->assertSame('', $before[1]);

        $this->post('kevin', $games, '60');

        $this->assertSame(1, preg_match($box, $this->page(), $after));
        $this->assertSame('60', $after[1]);
    }

    public function testASavedZeroShowsAsZero(): void
    {
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '0');

        $this->assertStringContainsString('min="0" value="0"', $this->page());
    }

    public function testTheSectionIsInSpanish(): void
    {
        $this->addClass('Games');

        $html = $this->page(['Accept-Language' => 'es']);

        $this->assertStringContainsString('name="setActivityMinutes"', $html);
        $this->assertStringNotContainsString('Daily minutes', $html);
        $this->assertStringNotContainsString('Saving a number', $html);
    }

    public function testRenamingTheActivityRenamesEachChildsOwnLimitAndTheBoxFollows(): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser('ana');
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '60');
        $this->post('ana', $games, '20');

        $this->service(ClassManagementServiceInterface::class)->renameClass($games, 'Juegos');

        $this->assertSame([], $this->limitsNamed('kevin', 'Games'));
        $this->assertSame([], $this->limitsNamed('ana', 'Games'));
        $this->assertCount(1, $this->limitsNamed('kevin', 'Juegos'));
        $this->assertCount(1, $this->limitsNamed('ana', 'Juegos'));
        $this->assertSame(1, preg_match(
            '#<input type="number" name="minutes" min="0" value="([^"]*)"[^>]*aria-label="Daily minutes of kevin for Juegos"#',
            $this->page(),
            $box
        ));
        $this->assertSame('60', $box[1]);
    }

    public function testRenamingKeepsTheNameOfALimitThatDoesNotCountTheActivity(): void
    {
        $games = $this->addClass('Games');
        $uncounted = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $this->service(ClassLimitMappingRepositoryInterface::class)->removeMapping($games, $uncounted);

        $this->service(ClassManagementServiceInterface::class)->renameClass($games, 'Juegos');

        $this->assertSame([$uncounted], $this->limitsNamed('kevin', 'Games'));
        $this->assertSame([], $this->limitsNamed('kevin', 'Juegos'));
    }

    public function testRenamingNeverTouchesTheTotal(): void
    {
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '60');
        $total = $this->nameOfTotal('kevin');

        $this->service(ClassManagementServiceInterface::class)->renameClass($games, 'Juegos');

        $this->assertSame($total, $this->nameOfTotal('kevin'));
    }

    public function testRenamingToTheTotalsNameLeavesTheOwnLimitAlone(): void
    {
        $games = $this->addClass('Games');
        $this->post('kevin', $games, '60');
        $total = $this->nameOfTotal('kevin');

        $this->service(ClassManagementServiceInterface::class)->renameClass($games, $total);

        $this->assertCount(1, $this->limitsNamed('kevin', 'Games'));
        $this->assertCount(1, $this->limitsNamed('kevin', $total), 'only the Total has that name');
        $this->assertSame($this->totalOf('kevin'), $this->limitsNamed('kevin', $total)[0]);
    }

    /** @param array<string, string> $headers */
    private function page(array $headers = []): string
    {
        return (string) $this->request($this->app, 'GET', '/', null, true, $headers)->getBody();
    }

    private function post(string $user, int $classId, string $minutes): \Psr\Http\Message\ResponseInterface
    {
        return $this->request($this->app, 'POST', '/', [
            'setActivityMinutes' => '1', 'userId' => $user, 'classId' => (string) $classId, 'minutes' => $minutes,
        ]);
    }

    private function addClass(string $name): int
    {
        return $this->service(ClassManagementServiceInterface::class)->addClass($name);
    }

    /** @return int[] ids of the child's limits with exactly that name */
    private function limitsNamed(string $user, string $name): array
    {
        $ids = [];
        foreach ($this->service(LimitRepositoryInterface::class)->findByUser($user) as $limit) {
            if ($limit->name === $name) {
                $ids[] = $limit->id;
            }
        }
        return $ids;
    }

    private function limitCount(string $user): int
    {
        return count($this->service(LimitRepositoryInterface::class)->findByUser($user));
    }

    /** @return array<string, string> */
    private function config(int $limitId): array
    {
        return $this->service(ConfigRepositoryInterface::class)->getLimitConfig($limitId);
    }

    private function totalOf(string $user): int
    {
        return (int) $this->service(UserRepositoryInterface::class)->findById($user)?->totalLimitId;
    }

    private function nameOfTotal(string $user): string
    {
        return (string) $this->service(LimitRepositoryInterface::class)->findById($this->totalOf($user))?->name;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        return $this->app->getContainer()?->get($id);
    }
}
