<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\RecordActivityService;
use Zieren\WYT\Domain\Defaults;

/** An activity can list sites: a browser window on one of them is that activity, whatever its title. */
final class SiteRuleTest extends WebTestCase
{
    private const TITLE = 'orks para colorear - Escuela: Microsoft Edge';

    private App $app;
    private int $school;
    private int $internet;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->get(UserManagementServiceInterface::class)->addUser('kevin');
        $classes = $this->get(ClassManagementServiceInterface::class);
        $this->school = $classes->addClass('School');
        $this->internet = $classes->addClass('Internet');
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function get(string $id): object
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        return $container->get($id);
    }

    private function addSite(int $classId, string $site): int
    {
        return $this->request($this->app, 'POST', '/', [
            'addSiteRule' => '1',
            'classId' => (string) $classId,
            'site' => $site,
        ])->getStatusCode();
    }

    private function classOf(?string $host, string $title = self::TITLE): int
    {
        $results = $this->get(RecordActivityService::class)->execute('kevin', '', [$title], [$host]);
        return $results[0]->classId;
    }

    /** @return list<string> */
    private function listedSites(): array
    {
        return array_column($this->connection->query("SELECT re FROM classification WHERE kind = 'site' ORDER BY re"), 're');
    }

    public function testAListedSiteAndItsSubdomainsAreThatActivity(): void
    {
        $this->addSite($this->school, 'https://www.Colegio.cl/');

        $this->assertSame(['colegio.cl'], $this->listedSites());
        $this->assertSame($this->school, $this->classOf('colegio.cl'));
        $this->assertSame($this->school, $this->classOf('aula.colegio.cl'));
        $this->assertSame(Defaults::DEFAULT_CLASS_ID, $this->classOf('micolegio.cl'), 'not a subdomain');
        $this->assertSame(Defaults::DEFAULT_CLASS_ID, $this->classOf('www.bing.com'));
        $this->assertSame(Defaults::DEFAULT_CLASS_ID, $this->classOf(null), 'no site known');
    }

    public function testAListedSiteWinsOverAnyTitlePattern(): void
    {
        $this->get(ClassificationManagementServiceInterface::class)->addClassification($this->internet, 1000, 'Microsoft Edge');
        $this->addSite($this->school, 'colegio.cl');

        $this->assertSame($this->school, $this->classOf('aula.colegio.cl'));
        $this->assertSame($this->internet, $this->classOf('www.bing.com'), 'other sites still go by title');
    }

    public function testTheMoreSpecificSiteWins(): void
    {
        $this->addSite($this->internet, 'google.com');
        $this->addSite($this->school, 'classroom.google.com');

        $this->assertSame($this->school, $this->classOf('classroom.google.com'));
        $this->assertSame($this->internet, $this->classOf('www.google.com'));
    }

    public function testASiteCannotBeListedTwiceOrWithAPage(): void
    {
        $this->addSite($this->school, 'colegio.cl');

        $this->assertSame(400, $this->addSite($this->internet, 'www.colegio.cl'));
        $this->assertSame(400, $this->addSite($this->school, 'youtube.com/shorts'));
        $this->assertSame(400, $this->addSite($this->school, 'not a site'));
        $this->assertSame(400, $this->addSite(Defaults::DEFAULT_CLASS_ID, 'bing.com'), 'Everything else has no list');
        $this->assertSame(['colegio.cl'], $this->listedSites());
    }

    public function testReclassifyingSortsTheHistoryBySiteToo(): void
    {
        $record = $this->get(RecordActivityService::class);
        $record->execute('kevin', '', ['Tarea'], ['aula.colegio.cl']);
        $record->execute('kevin', '', ['Otra cosa'], ['www.bing.com']);
        $this->addSite($this->school, 'colegio.cl');

        $this->get(ClassManagementServiceInterface::class)->reclassify(new DateTimeImmutable('-1 day'));

        $this->assertSame(
            ['Otra cosa' => Defaults::DEFAULT_CLASS_ID, 'Tarea' => $this->school],
            $this->storedClasses()
        );
    }

    public function testDeletingTheActivityReturnsItsHistoryAndFreesTheSite(): void
    {
        $this->addSite($this->school, 'colegio.cl');
        $this->classOf('colegio.cl', 'Tarea');

        $this->get(ClassManagementServiceInterface::class)->removeClass($this->school);

        $this->assertSame(['Tarea' => Defaults::DEFAULT_CLASS_ID], $this->storedClasses());
        $this->assertSame([], $this->listedSites());
    }

    /** @return array<string, int> class id by window title */
    private function storedClasses(): array
    {
        $classes = [];
        foreach ($this->connection->query('SELECT title, class_id FROM activity ORDER BY title') as $row) {
            $classes[$row['title']] = (int) $row['class_id'];
        }
        return $classes;
    }

    public function testTheActivityCardListsItsSitesAndRemovesThem(): void
    {
        $this->addSite($this->school, 'colegio.cl');
        $id = (string) $this->connection->queryFirstRow("SELECT id FROM classification WHERE kind = 'site'")['id'];

        $html = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('<code class="site-name">colegio.cl</code>', $html);
        $this->assertStringContainsString('name="addSiteRule"', $html);
        $this->assertStringNotContainsString('value="colegio.cl"', $html, 'not shown as a title pattern');
        $this->assertStringContainsString('the higher number wins', $html);

        $this->request($this->app, 'POST', '/', ['removeClassification' => '1', 'classificationId' => $id]);
        $this->assertSame([], $this->listedSites());
    }
}
