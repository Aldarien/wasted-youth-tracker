<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * A typo in the mail settings breaks what shows or sends email, and nothing else: the settings are read
 * only where the alerts are read (the alerts page and GET /alerts fail, as they always did).
 */
final class InvalidMailSettingsTest extends PageTestCase
{
    private const SETTINGS = [
        'SMTP_HOST' => 'mail.example.org',
        'MAIL_FROM' => 'alerts@example.org',
        'MAIL_TO' => 'parent@example.org',
        'SMTP_ENCRYPTION' => 'ssl',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::SETTINGS as $name => $value) {
            $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::SETTINGS) as $name) {
            unset($_ENV[$name]);
        }
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function pagesWithoutEmail(): array
    {
        return [
            'console' => ['/'],
            'child' => ['/children/ana'],
            'charts' => ['/charts'],
            'report' => ['/report'],
            'live alerts' => ['/alerts/live'],
        ];
    }

    #[DataProvider('pagesWithoutEmail')]
    public function testThePageStillLoads(string $path): void
    {
        $this->addChild('ana');

        $this->page($path);
    }

    public function testTheParentApiStillBuilds(): void
    {
        $this->assertInstanceOf(ParentApi::class, $this->service(ParentApi::class));
    }

    public function testBlockNowStillWorks(): void
    {
        $this->addChild('ana');
        $total = (string) $this->service(UserRepositoryInterface::class)->findById('ana')?->totalLimitId;

        $response = $this->request($this->app, 'POST', '/', [
            'quickBlock' => '1', 'userId' => 'ana', 'limitId' => $total, 'duration' => 'today',
        ]);

        $this->assertSame(303, $response->getStatusCode());
    }

    public function testTheAlertsPageStillFailsAndNamesTheSetting(): void
    {
        $this->expectExceptionMessage('SMTP_ENCRYPTION');

        $this->request($this->app, 'GET', '/alerts');
    }
}
