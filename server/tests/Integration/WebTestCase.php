<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Entity\ParentUser;
use Zieren\WYT\Infrastructure\Http\App as WytApp;
use Zieren\WYT\Infrastructure\Persistence\PdoParentRepository;
use Zieren\WYT\Infrastructure\Security\PasswordHasher;
use Zieren\WYT\Tests\Support\ArrayParentSession;

/** Boots the real Slim app (routes, middleware, DI) against the disposable test database. */
abstract class WebTestCase extends IntegrationTestCase
{
    protected ArrayParentSession $session;
    protected ?string $previousAuthMode = null;

    protected function tearDown(): void
    {
        unset($_ENV['AUTH_MODE']);
        putenv('AUTH_MODE');
        parent::tearDown();
    }

    protected function buildApp(string $authMode = 'session'): App
    {
        $_ENV['AUTH_MODE'] = $authMode;
        putenv('AUTH_MODE=' . $authMode);
        $bootstrap = dirname(__DIR__, 2) . '/bootstrap';
        $app = WytApp::create($bootstrap);
        (require $bootstrap . '/routes.php')($app);
        $this->session = new ArrayParentSession();
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set(ParentSessionInterface::class, $this->session);
        return $app;
    }

    protected function createParent(string $username = 'mum', string $password = 'correct-horse-battery'): ParentUser
    {
        return (new PdoParentRepository($this->connection))->add(
            new ParentUser(null, $username, (new PasswordHasher())->hash($password), time())
        );
    }

    /**
     * Sends the request with the session's CSRF token on POSTs unless $csrf is false.
     *
     * @param array<string, string>|null $form
     */
    protected function request(App $app, string $method, string $path, ?array $form = null, bool $csrf = true, array $headers = []): ResponseInterface
    {
        $request = new ServerRequest($method, $path, $headers);
        if ($csrf && $method === 'POST') {
            // Behave like a browser that loaded the form: send this session's token.
            $form = ($form ?? []) + ['_csrf' => $this->session->csrfToken()];
        }
        if ($form !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody($form);
        }
        return $app->handle($request);
    }
}
