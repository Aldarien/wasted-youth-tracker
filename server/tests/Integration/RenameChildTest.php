<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;

/** A child can be renamed; what was recorded for them moves with the name. */
final class RenameChildTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $users = $this->app->getContainer()?->get(UserManagementServiceInterface::class);
        $users->addUser('kevin');
        $users->addUser('lena');
    }

    /** @param array<string, string> $form */
    private function post(array $form, string $path = '/children/kevin'): \Psr\Http\Message\ResponseInterface
    {
        return $this->request($this->app, 'POST', $path, $form, true, ['Referer' => 'http://localhost' . $path]);
    }

    private function get(string $path): \Psr\Http\Message\ResponseInterface
    {
        return $this->request($this->app, 'GET', $path);
    }

    public function testRenamingKeepsTheSettingsListsAndLimits(): void
    {
        $this->post(['setUserConfig' => '1', 'selectedUser' => 'kevin', 'configKey' => 'sample_interval_seconds', 'configValue' => '30']);
        $this->post(['addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'tiktok.com']);

        $response = $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => 'Kai']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/children/Kai', $response->getHeaderLine('Location'));
        $this->assertSame(404, $this->get('/children/kevin')->getStatusCode());
        $html = (string) $this->get('/children/Kai')->getBody();
        $this->assertStringContainsString('<h1>Kai</h1>', $html);
        $this->assertStringContainsString('tiktok.com', $html, 'the block list moved');
        $this->assertStringContainsString('value="30"', $html, 'the setting moved');
        $this->assertStringContainsString('Total', $html, 'the Total limit moved');
        $limits = $this->app->getContainer()?->get(LimitRepositoryInterface::class);
        $this->assertNotEmpty($limits->findByUser('Kai'));
        $this->assertEmpty($limits->findByUser('kevin'));
    }

    public function testOnlyTheLetterCaseCanChange(): void
    {
        $this->post(['addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'tiktok.com']);

        $response = $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => 'Kevin']);

        $this->assertSame(303, $response->getStatusCode());
        $html = (string) $this->get('/children/Kevin')->getBody();
        $this->assertStringContainsString('<h1>Kevin</h1>', $html);
        $this->assertStringContainsString('tiktok.com', $html);
    }

    public function testARefusalSaysWhy(): void
    {
        $response = $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => 'LENA']);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('already a child called lena', (string) $response->getBody());
    }

    public function testANameInUseOrAnInvalidOneIsRefused(): void
    {
        $this->assertSame(400, $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => 'lena'])->getStatusCode());
        $this->assertSame(400, $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => 'a/b'])->getStatusCode());
        $this->assertSame(400, $this->post(['renameUser' => '1', 'userId' => 'kevin', 'newName' => str_repeat('x', 33)])->getStatusCode());
        $this->assertSame(200, $this->get('/children/kevin')->getStatusCode(), 'nothing changed');
    }

    public function testTheChildPageOffersTheRename(): void
    {
        $html = (string) $this->get('/children/kevin')->getBody();
        $this->assertStringContainsString('name="renameUser"', $html);
    }
}
