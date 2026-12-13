<?php
namespace Zieren\WYT\Infrastructure\Http;

use GlobIterator;
use RuntimeException;
use Throwable;
use DI\ContainerBuilder;
use DI\Bridge\Slim\Bridge as SlimBridge;
use Psr\Log\LoggerInterface;
use Slim\App as SlimApp;

class App extends SlimApp
{
    private const MIN_PHP_VERSION = '8.1';

    public static function create(
        string $bootstrapDirectory,
        array $customFolderNames = ['definitions' => 'settings', 'autowires' => 'setups']
    ): SlimApp
    {
        App::checkRequirements();
        \Zieren\WYT\Infrastructure\Config\AppTimezone::apply(new \Zieren\WYT\Infrastructure\Config\EnvironmentConfig());

        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);

        $folders = array_intersect_key($customFolderNames, array_flip(['definitions', 'autowires']));

        foreach ($folders as $folderName) {
            $folder = implode(DIRECTORY_SEPARATOR, [$bootstrapDirectory, $folderName]);
            if (!is_dir($folder)) {
                continue;
            }
            $files = new GlobIterator("$folder/*.php");
            foreach ($files as $filePath => $file) {
                $builder->addDefinitions($filePath);
            }
        }

        try {
            $app = SlimBridge::create($builder->build());
        } catch (Throwable $exception) {
            throw new RuntimeException('Failed to create application: [' . $exception::class . '] ' . $exception->getMessage());
        }

        $app->getContainer()->get(\Zieren\WYT\Infrastructure\Health\StartupHealthCheck::class)->validate();

        // Added first, so it runs innermost, right around routing.
        $app->add(new HttpExceptionMiddleware($app->getContainer()->get(LoggerInterface::class)));
        $app->addBodyParsingMiddleware();
        $app->add(new \Zieren\WYT\Infrastructure\I18n\PreferencesMiddleware(
            $app->getContainer()->get(\Zieren\WYT\Infrastructure\I18n\Preferences::class),
            trim((string) (new \Zieren\WYT\Infrastructure\Config\EnvironmentConfig())->getString('APP_LANGUAGE', '')) !== ''
        ));
        $app->add(new HttpsRedirectMiddleware(
            $app->getContainer()->get('http.force_https')
        ));
        $app->add(new SecurityHeadersMiddleware(
            $app->getContainer()->get('http.force_https')
        ));
        $app->add(new MetricsMiddleware(
            $app->getContainer()->get(\Zieren\WYT\Infrastructure\Metrics\MetricsStore::class),
            $app->getContainer()->get(LoggerInterface::class)
        ));
        $app->add(new RequestLoggingMiddleware(
            $app->getContainer()->get(LoggerInterface::class),
            $app->getContainer()->get('http.slow_request_ms')
        ));

        return $app;
    }

    public static function checkRequirements(): void
    {
        $unmet = [];
        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION) < 0) {
            $unmet[] = 'PHP version '.self::MIN_PHP_VERSION.' is required, but this is '.PHP_VERSION.'.';
        }
        if (!class_exists(\PDO::class) || !in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            $unmet[] = 'The PDO MySQL driver is missing.';
        }
        try {
            $dbName = (new \Zieren\WYT\Infrastructure\Config\EnvironmentConfig())->getString('DB_NAME');
        } catch (\RuntimeException $exception) {
            $unmet[] = $exception->getMessage();
            $dbName = 'unreadable';
        }
        if (!$dbName) {
            $unmet[] = 'The DB_NAME environment variable is missing.';
        }
        $zoneProblem = \Zieren\WYT\Infrastructure\Config\AppTimezone::problem(
            new \Zieren\WYT\Infrastructure\Config\EnvironmentConfig()
        );
        if ($zoneProblem !== null) {
            $unmet[] = $zoneProblem;
        }
        if (!$unmet) {
            return;
        }
        $message = '<p><b>The following requirements are not met:</b></p>'
            . '<ul><li>' . implode('</li><li>', $unmet) . '</li></ul><hr />';

        throw new RuntimeException($message);
    }
}
