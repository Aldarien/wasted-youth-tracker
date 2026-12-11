<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository;

final class AuditTrailTest extends WebTestCase
{
    public function testAdminPostIsRecordedWithTheSignedInParent(): void
    {
        $parent = $this->createParent('mum');
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);

        $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $rows = $this->connection->query('SELECT parent_id, action, subject FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame((int) $parent->id, (int) $rows[0]['parent_id']);
        $this->assertSame('AddUserCommand', $rows[0]['action']);
        $this->assertSame('kid', $rows[0]['subject']);
    }

    public function testProxyModeRecordsWithoutAParent(): void
    {
        $app = $this->buildApp('proxy');

        $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $rows = $this->connection->query('SELECT parent_id, action FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['parent_id']);
    }

    public function testRejectedRequestsAreNotRecorded(): void
    {
        $app = $this->buildApp('proxy');

        $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid'], false);

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testFirstParentPasswordNeverReachesTheLog(): void
    {
        $app = $this->buildApp('session');

        $this->request($app, 'POST', '/setup', [
            'username' => 'mum', 'password' => 'correct-horse-battery', 'passwordConfirm' => 'correct-horse-battery',
        ]);

        $rows = $this->connection->query('SELECT action, subject, detail FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame('CreateFirstParentCommand', $rows[0]['action']);
        $this->assertStringNotContainsString('correct-horse-battery', $rows[0]['detail']);
    }

    public function testAdvancedTabListsRecentActivity(): void
    {
        $parent = $this->createParent('mum');
        $app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString('Parent activity', $html);
        $this->assertStringContainsString('AddUserCommand', $html);
        $this->assertStringContainsString('<td>mum</td>', $html);
    }

    public function testATokensChangeIsListedAsItsParentViaTheToken(): void
    {
        $signedIn = $this->createParent('mum');
        $owner = $this->createParent('dad');
        $token = (new PdoParentTokenRepository($this->connection))->add(
            new ParentToken(null, (int) $owner->id, '<laptop>', TokenLevel::Daily, str_repeat('a', 64), 1, 9000)
        );
        $app = $this->buildApp('session');
        $this->session->login((int) $signedIn->id);
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->get(TokenIdentity::class)->set($token);

        $this->request($app, 'POST', '/', ['addUser' => '1', 'userId' => 'kid']);
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertStringContainsString('<td>dad (via &lt;laptop&gt;)</td>', $html);
    }

    public function testActivityListIsCappedAtFifty(): void
    {
        $app = $this->buildApp('proxy');
        for ($i = 1; $i <= 55; $i++) {
            $this->connection->insert('audit_log', [
                'parent_id' => null, 'action' => 'Seed' . $i, 'subject' => '', 'detail' => '', 'created_at' => $i,
            ]);
        }

        $html = (string) $this->request($app, 'GET', '/')->getBody();

        $this->assertSame(50, substr_count($html, '<td>Seed'));
        $this->assertStringContainsString('<td>Seed55</td>', $html);
        $this->assertStringNotContainsString('<td>Seed5</td>', $html);
    }
}
