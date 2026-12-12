<?php

use function DI\create;
use function DI\get;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\Logging\SensitiveDataProcessor;

return [
    EnvironmentConfig::class => create(EnvironmentConfig::class),

    \Zieren\WYT\Infrastructure\Health\StartupHealthCheck::class =>
        create(\Zieren\WYT\Infrastructure\Health\StartupHealthCheck::class)
            ->constructor(
                get(EnvironmentConfig::class),
                get(\Zieren\WYT\Infrastructure\Persistence\Connection::class),
                get('runtime.directories')
            ),

    Twig::class => static function (
        \Zieren\WYT\Infrastructure\Config\AuthMode $authMode,
        \Zieren\WYT\Application\Service\CsrfTokenService $csrf,
        \Psr\Container\ContainerInterface $container
    ): Twig {
        $twigCache = $container->get('twig.cache');
        $twig = Twig::create(__DIR__ . '/../../resources/views', [
            'cache' => $twigCache,
            // Templates are baked into the image, but stay correct for the dev bind mount.
            'auto_reload' => true,
        ]);
        $twig->getEnvironment()->addGlobal('authMode', $authMode->value);
        // Static files are cached for a week: a changing query string makes a new release's
        // styles and scripts load at once instead of after the old copy expires.
        $hash = '';
        foreach (['css/wasted.css', 'js/index.js', 'js/toasts.js', 'js/copy.js'] as $asset) {
            $hash .= (string) @md5_file(__DIR__ . '/../../public/assets/' . $asset);
        }
        $twig->getEnvironment()->addGlobal('assetVersion', substr(md5($hash), 0, 10));
        // t('…'), language and theme of the person looking at the page.
        $twig->addExtension(new \Zieren\WYT\Infrastructure\I18n\TwigPreferencesExtension(
            $container->get(\Zieren\WYT\Infrastructure\I18n\Preferences::class)
        ));
        // {{ csrf_field() }} emits the hidden CSRF input; required inside every POST form.
        $twig->addExtension(new \Zieren\WYT\Infrastructure\Http\CsrfTwigExtension($csrf));
        $twig->getEnvironment()->addGlobal('alertBanner', $container->get(\Zieren\WYT\Infrastructure\Http\AlertBanner::class));
        return $twig;
    },

    \Zieren\WYT\Infrastructure\I18n\Preferences::class => static function (EnvironmentConfig $config) {
        $language = strtolower(trim((string) $config->getString('APP_LANGUAGE', '')));
        return new \Zieren\WYT\Infrastructure\I18n\Preferences(
            isset(\Zieren\WYT\Infrastructure\I18n\Preferences::LANGUAGES[$language]) ? $language : 'en'
        );
    },

    \Zieren\WYT\Infrastructure\Config\AuthMode::class => static function (EnvironmentConfig $config) {
        return \Zieren\WYT\Infrastructure\Config\AuthMode::fromConfig($config);
    },

    // Nothing under the application directory is written at runtime (the container root filesystem
    // is read-only): file logs and the Twig cache default to the system temp directory.
    // An explicitly empty LOG_DIRECTORY disables file logging (stderr only); an empty
    // TWIG_CACHE_DIR disables the template cache.
    'log.directory' => static function (EnvironmentConfig $config): string {
        return $config->getString('LOG_DIRECTORY') ?? sys_get_temp_dir() . '/wyt/logs';
    },

    'twig.cache' => static function (EnvironmentConfig $config): string|false {
        $directory = $config->getString('TWIG_CACHE_DIR') ?? sys_get_temp_dir() . '/wyt/twig';
        return $directory === '' ? false : $directory;
    },

    'session.driver' => static function (EnvironmentConfig $config): string {
        $driver = strtolower($config->getString('SESSION_DRIVER', 'file') ?? 'file');
        if (!in_array($driver, ['file', 'database'], true)) {
            throw new \RuntimeException('SESSION_DRIVER must be "file" or "database", got: ' . $driver);
        }
        return $driver;
    },

    // Directories the process must be able to write to; checked at startup (StartupHealthCheck).
    'runtime.directories' => static function (\Psr\Container\ContainerInterface $container): array {
        $logDirectory = $container->get('log.directory');
        $twigCache = $container->get('twig.cache');
        $sessionDriver = $container->get('session.driver');
        $directories = [];
        if ($logDirectory !== '') {
            $directories['LOG_DIRECTORY'] = $logDirectory;
        }
        if ($twigCache !== false) {
            $directories['TWIG_CACHE_DIR'] = $twigCache;
        }
        if ($sessionDriver === 'file') {
            $directories['session.save_path'] = session_save_path() ?: sys_get_temp_dir();
        }
        return $directories;
    },

    'http.force_https' => static function (EnvironmentConfig $config): bool {
        return $config->getBool('FORCE_HTTPS', false);
    },

    'http.slow_request_ms' => static function (EnvironmentConfig $config): int {
        return $config->getPositiveInt('LOG_SLOW_REQUEST_MS', 1000);
    },

    LoggerInterface::class => static function (EnvironmentConfig $config): LoggerInterface {
        $logDirectory = $config->getString('LOG_DIRECTORY') ?? sys_get_temp_dir() . '/wyt/logs';
        // Not fatal here: StartupHealthCheck reports an unusable directory with a clear message.
        if ($logDirectory !== '' && !is_dir($logDirectory)) {
            @mkdir($logDirectory, 0750, true);
        }

        $logLevelName = strtoupper($config->getString('LOG_LEVEL') ?? 'INFO');
        try {
            $logLevel = Level::fromName($logLevelName);
        } catch (\ValueError|\UnhandledMatchError $exception) {
            throw new \RuntimeException('Invalid LOG_LEVEL: ' . $logLevelName, 0, $exception);
        }

        $maxFiles = $config->getPositiveInt('LOG_MAX_FILES', 14);
        $logToStderr = $config->getBool('LOG_STDERR', true) || $logDirectory === '';

        $formatter = new JsonFormatter(
            JsonFormatter::BATCH_MODE_NEWLINES,
            true,
            false,
            false
        );
        $logger = new Logger('wasted-youth-tracker');
        $logger->pushProcessor(new SensitiveDataProcessor());
        if ($logDirectory !== '') {
            $fileHandler = new RotatingFileHandler(
                $logDirectory . '/application.log',
                $maxFiles,
                $logLevel,
                true,
                null,
                true
            );
            $fileHandler->setFormatter($formatter);
            $logger->pushHandler(new WhatFailureGroupHandler([$fileHandler]));
        }

        if ($logToStderr) {
            $stderrHandler = new StreamHandler('php://stderr', $logLevel);
            $stderrHandler->setFormatter($formatter);
            $logger->pushHandler($stderrHandler);
        }

        return $logger;
    },

    \Zieren\WYT\Domain\Clock::class => create(\Zieren\WYT\Infrastructure\Clock\SystemClock::class),

    'db.host' => static fn (EnvironmentConfig $config) => $config->getString('DB_HOST') ?? 'localhost',
    'db.name' => static fn (EnvironmentConfig $config) => $config->getString('DB_NAME') ?? '',
    'db.user' => static fn (EnvironmentConfig $config) => $config->getString('DB_USER') ?? '',
    'db.password' => static fn (EnvironmentConfig $config) => $config->getString('DB_PASS') ?? '',
    'db.encoding' => 'latin1',

    \Zieren\WYT\Infrastructure\Persistence\Connection::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoConnection::class)
            ->constructor(
                get(LoggerInterface::class),
                get('db.name'),
                get('db.user'),
                get('db.password'),
                get('db.encoding'),
                get('db.host')
            ),

    \Zieren\WYT\Domain\Repository\UserRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoUserRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoLimitRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\DeviceRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoDeviceAccountRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\EnrollmentTokenRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoEnrollmentTokenRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoUninstallCodeRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Application\Service\UninstallCodeService::class =>
        create(\Zieren\WYT\Application\Service\UninstallCodeService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\UninstallCodeRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\DeviceRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class),
                get(\Zieren\WYT\Domain\Audit\AuditLogger::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Domain\Security\SignatureVerifierInterface::class =>
        create(\Zieren\WYT\Infrastructure\Security\SodiumSignatureVerifier::class)
            ->constructor(get(\Zieren\WYT\Domain\Clock::class)),

    \Zieren\WYT\Domain\Repository\NonceStoreInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoNonceStore::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Application\Service\NonceGuard::class =>
        create(\Zieren\WYT\Application\Service\NonceGuard::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\NonceStoreInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Application\Service\EnrollDeviceService::class =>
        create(\Zieren\WYT\Application\Service\EnrollDeviceService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Security\SignatureVerifierInterface::class),
                get(\Zieren\WYT\Application\Service\NonceGuard::class),
                get(\Zieren\WYT\Application\Service\EnrollmentTokenService::class),
                get(\Zieren\WYT\Domain\Repository\DeviceRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Application\Service\EnrollmentTokenService::class =>
        create(\Zieren\WYT\Application\Service\EnrollmentTokenService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\EnrollmentTokenRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoClassLimitMappingRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\LimitOverlapQueryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoLimitOverlapQuery::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoClassRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoClassificationRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\OverrideRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoOverrideRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\ActivityPruningRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\WindowTitleSearchRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\ActivityReclassificationRepositoryInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository::class),

    \Zieren\WYT\Domain\Repository\TransactionManagerInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\LogPruningInterface::class =>
        create(\Zieren\WYT\Infrastructure\Logging\LogPruner::class)
            ->constructor(get(LoggerInterface::class), get('log.directory')),

    \Zieren\WYT\Infrastructure\Persistence\DatabaseInitializer::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\DatabaseInitializer::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Service\SlotParser::class =>
        create(\Zieren\WYT\Domain\Service\SlotParser::class)
            ->constructor(get(\Zieren\WYT\Domain\Clock::class)),

    \Zieren\WYT\Domain\Service\ClassificationService::class =>
        create(\Zieren\WYT\Domain\Service\ClassificationService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class)
            ),

    \Zieren\WYT\Domain\Service\TimeCalculationService::class =>
        create(\Zieren\WYT\Domain\Service\TimeCalculationService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Domain\Service\SlotParser::class)
            ),

    \Zieren\WYT\Domain\Service\ActivityReclassificationService::class =>
        create(\Zieren\WYT\Domain\Service\ActivityReclassificationService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ActivityReclassificationRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Service\RecordActivityService::class =>
        create(\Zieren\WYT\Application\Service\RecordActivityService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Domain\Service\ClassificationService::class),
                get(\Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class)
            ),

    \Zieren\WYT\Application\Service\RxService::class =>
        create(\Zieren\WYT\Application\Service\RxService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Application\Service\RecordActivityService::class),
                get(\Zieren\WYT\Domain\Service\TimeCalculationService::class),
                get(\Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\OverrideRepositoryInterface::class)
            ),

    \Zieren\WYT\Domain\Repository\BatchKeyStoreInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoBatchKeyStore::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Application\Service\RxBatchService::class =>
        static function (
            \Zieren\WYT\Domain\Clock $clock,
            \Zieren\WYT\Application\Service\RxService $rx,
            \Zieren\WYT\Application\Service\RecordActivityService $record,
            \Zieren\WYT\Domain\Repository\ActivityRecordRepositoryInterface $activity,
            \Zieren\WYT\Domain\Repository\UserRepositoryInterface $users,
            \Zieren\WYT\Domain\Repository\BatchKeyStoreInterface $keys,
            \Zieren\WYT\Domain\Repository\TransactionManagerInterface $transactions,
            EnvironmentConfig $config
        ): \Zieren\WYT\Application\Service\RxBatchService {
            return new \Zieren\WYT\Application\Service\RxBatchService(
                $clock,
                $rx,
                $record,
                $activity,
                $users,
                $keys,
                $transactions,
                $config->getPositiveInt('RX_BATCH_MAX_AGE_SECONDS', \Zieren\WYT\Application\Action\V1\PostRxV1Action::DEFAULT_MAX_AGE_SECONDS)
            );
        },

    \Zieren\WYT\Application\Action\V1\PostRxV1Action::class =>
        static function (
            \Zieren\WYT\Application\Service\RxService $rx,
            \Zieren\WYT\Domain\Clock $clock,
            \Zieren\WYT\Application\Service\DeviceAccountService $accounts,
            \Zieren\WYT\Application\Service\RxBatchService $batches,
            \Zieren\WYT\Application\Service\DeviceConfigService $deviceConfig,
            \Zieren\WYT\Application\Command\CommandBus $commandBus,
            \Zieren\WYT\Application\Service\ClientUpdateService $updates,
            EnvironmentConfig $config
        ): \Zieren\WYT\Application\Action\V1\PostRxV1Action {
            return new \Zieren\WYT\Application\Action\V1\PostRxV1Action(
                $rx,
                $clock,
                $accounts,
                $batches,
                $deviceConfig,
                $config->getPositiveInt('RX_BATCH_MAX_SKEW_SECONDS', \Zieren\WYT\Application\Action\V1\PostRxV1Action::DEFAULT_MAX_SKEW_SECONDS),
                $config->getPositiveInt('RX_BATCH_MAX_AGE_SECONDS', \Zieren\WYT\Application\Action\V1\PostRxV1Action::DEFAULT_MAX_AGE_SECONDS),
                $commandBus,
                $updates
            );
        },

    \Zieren\WYT\Application\Service\ClientConfigService::class =>
        create(\Zieren\WYT\Application\Service\ClientConfigService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Application\Service\DeviceConfigService::class =>
        create(\Zieren\WYT\Application\Service\DeviceConfigService::class)
            ->constructor(
                get(\Zieren\WYT\Application\Service\ClientConfigService::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Service\ConfigManagementService::class =>
        create(\Zieren\WYT\Application\Service\ConfigManagementService::class)
            ->constructor(get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class)),

    \Zieren\WYT\Application\Service\RuleFromActivityService::class =>
        create(\Zieren\WYT\Application\Service\RuleFromActivityService::class)
            ->constructor(
                get(\Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Query\DashboardQueryService::class =>
        create(\Zieren\WYT\Application\Query\DashboardQueryService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\OverrideRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Service\TimeCalculationService::class)
            ),

    \Zieren\WYT\Application\Service\AdminViewService::class =>
        create(\Zieren\WYT\Application\Service\AdminViewService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Application\Query\DashboardQueryService::class),
                get(\Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Event\EventDispatcher::class =>
        get(\Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher::class),

    \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher::class =>
        \DI\factory(static function (
            \Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface $classLimitMappingRepository,
            \Zieren\WYT\Domain\Repository\ConfigRepositoryInterface $configRepository,
            \Zieren\WYT\Domain\Repository\UserRepositoryInterface $userRepository,
            \Zieren\WYT\Domain\Repository\LimitRepositoryInterface $limitRepository
        ): \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher {
            $dispatcher = new \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher();
            $dispatcher->listen(
                \Zieren\WYT\Domain\Event\UserCreated::class,
                new \Zieren\WYT\Application\Event\MapNewUserToAllClasses($classLimitMappingRepository)
            );
            $dispatcher->listen(
                \Zieren\WYT\Domain\Event\UserCreated::class,
                new \Zieren\WYT\Application\Event\ApplyTotalLimitDefaultConfig($configRepository)
            );
            $dispatcher->listen(
                \Zieren\WYT\Domain\Event\ClassCreated::class,
                new \Zieren\WYT\Application\Event\MapNewClassToTotalLimits($userRepository, $classLimitMappingRepository)
            );
            $dispatcher->listen(
                \Zieren\WYT\Domain\Event\ClassRenamed::class,
                new \Zieren\WYT\Application\Event\RenameActivityLimits(
                    $userRepository,
                    $configRepository,
                    $classLimitMappingRepository,
                    $limitRepository
                )
            );
            return $dispatcher;
        }),

    \Zieren\WYT\Application\Service\UserManagementService::class =>
        create(\Zieren\WYT\Application\Service\UserManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Application\Event\EventDispatcher::class)
            ),

    \Zieren\WYT\Application\Service\LimitManagementService::class =>
        create(\Zieren\WYT\Application\Service\LimitManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Service\SlotParser::class)
            ),

    \Zieren\WYT\Application\Service\ClassManagementService::class =>
        create(\Zieren\WYT\Application\Service\ClassManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class),
                get(\Zieren\WYT\Domain\Service\ActivityReclassificationService::class),
                get(\Zieren\WYT\Application\Event\EventDispatcher::class)
            ),

    \Zieren\WYT\Application\Service\ClassificationManagementService::class =>
        create(\Zieren\WYT\Application\Service\ClassificationManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Service\MappingManagementService::class =>
        create(\Zieren\WYT\Application\Service\MappingManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Service\ActivityMinutesService::class =>
        create(\Zieren\WYT\Application\Service\ActivityMinutesService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface::class),
                get(\Zieren\WYT\Domain\Repository\TransactionManagerInterface::class)
            ),

    \Zieren\WYT\Application\Service\OverrideManagementService::class =>
        create(\Zieren\WYT\Application\Service\OverrideManagementService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\OverrideRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\LimitOverlapQueryInterface::class),
                get(\Zieren\WYT\Domain\Service\SlotParser::class)
            ),

    \Zieren\WYT\Application\Service\PruningService::class =>
        create(\Zieren\WYT\Application\Service\PruningService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ActivityPruningRepositoryInterface::class),
                get(\Psr\Log\LoggerInterface::class),
                get(\Zieren\WYT\Domain\Repository\LogPruningInterface::class)
            ),

    \Zieren\WYT\Application\Service\RetentionService::class =>
        create(\Zieren\WYT\Application\Service\RetentionService::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),
    \Zieren\WYT\Application\Service\Contract\RetentionServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\RetentionService::class),

    \Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\ClassManagementService::class),
    \Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\ClassificationManagementService::class),
    \Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\LimitManagementService::class),
    \Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\MappingManagementService::class),
    \Zieren\WYT\Application\Service\Contract\OverrideManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\OverrideManagementService::class),
    \Zieren\WYT\Application\Service\Contract\ConfigManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\ConfigManagementService::class),
    \Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\UserManagementService::class),
    \Zieren\WYT\Application\Service\Contract\RuleFromActivityServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\RuleFromActivityService::class),
    \Zieren\WYT\Application\Service\Contract\PruningServiceInterface::class =>
        get(\Zieren\WYT\Application\Service\PruningService::class),

    \Zieren\WYT\Application\Command\CommandBus::class =>
        \DI\factory(static function (
            \Zieren\WYT\Domain\Clock $clock,
            \Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface $classManagementService,
            \Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface $classificationManagementService,
            \Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface $limitManagementService,
            \Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface $mappingManagementService,
            \Zieren\WYT\Application\Service\Contract\OverrideManagementServiceInterface $overrideManagementService,
            \Zieren\WYT\Application\Service\ActivityMinutesService $activityMinutesService,
            \Zieren\WYT\Application\Service\Contract\ConfigManagementServiceInterface $configManagementService,
            \Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface $userManagementService,
            \Zieren\WYT\Application\Service\Contract\RuleFromActivityServiceInterface $ruleFromActivityService,
            \Zieren\WYT\Application\Service\Contract\PruningServiceInterface $pruningService,
            \Zieren\WYT\Application\Service\Contract\RetentionServiceInterface $retentionService,
            \Zieren\WYT\Application\Command\LoginHandler $loginHandler,
            \Zieren\WYT\Application\Command\CreateFirstParentHandler $createFirstParentHandler,
            \Zieren\WYT\Application\Command\AddDeviceHandler $addDeviceHandler,
            \Zieren\WYT\Application\Command\RevokeDeviceHandler $revokeDeviceHandler,
            \Zieren\WYT\Application\Command\ApproveClientUpdateHandler $approveClientUpdateHandler,
            \Zieren\WYT\Application\Command\IssueUninstallCodeHandler $issueUninstallCodeHandler,
            \Zieren\WYT\Application\Command\DeviceAccountHandler $deviceAccountHandler,
            \Zieren\WYT\Application\Command\ParentTokenHandler $parentTokenHandler,
            \Zieren\WYT\Application\Service\AlertEvaluator $alertEvaluator,
            \Zieren\WYT\Application\Service\AlertCommandHandler $alertCommandHandler,
            \Zieren\WYT\Application\Service\TimeRequestService $timeRequestService,
            \Zieren\WYT\Application\Service\MinutesGrantService $minutesGrantService,
            \Zieren\WYT\Domain\Repository\TransactionManagerInterface $transactions,
            \Zieren\WYT\Domain\Audit\AuditLogger $auditLogger,
            \Zieren\WYT\Application\Service\Contract\ParentSessionInterface $parentSession,
            LoggerInterface $logger,
            \Zieren\WYT\Application\Audit\TokenIdentity $tokenIdentity
        ): \Zieren\WYT\Application\Command\CommandBus {
            $bus = new \Zieren\WYT\Application\Command\CommandBus();

            $bus->register(\Zieren\WYT\Application\Command\AddClassCommand::class, static function (\Zieren\WYT\Application\Command\AddClassCommand $command) use ($classManagementService): void {
                $classManagementService->addClass($command->name->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\RenameClassCommand::class, static function (\Zieren\WYT\Application\Command\RenameClassCommand $command) use ($classManagementService): void {
                $classManagementService->renameClass($command->classId, $command->className->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveClassCommand::class, static function (\Zieren\WYT\Application\Command\RemoveClassCommand $command) use ($classManagementService): void {
                $classManagementService->removeClass($command->classId);
            });
            $bus->register(\Zieren\WYT\Application\Command\ReclassifyCommand::class, static function (\Zieren\WYT\Application\Command\ReclassifyCommand $command) use ($classManagementService): void {
                $classManagementService->reclassify($command->from);
            });

            $bus->register(\Zieren\WYT\Application\Command\AddClassificationCommand::class, static function (\Zieren\WYT\Application\Command\AddClassificationCommand $command) use ($classificationManagementService): void {
                $classificationManagementService->addClassification($command->classId, $command->priority, $command->regex->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\AddSiteRuleCommand::class, static function (\Zieren\WYT\Application\Command\AddSiteRuleCommand $command) use ($classificationManagementService): void {
                $classificationManagementService->addSite($command->classId, $command->site->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\ChangeClassificationCommand::class, static function (\Zieren\WYT\Application\Command\ChangeClassificationCommand $command) use ($classificationManagementService): void {
                $classificationManagementService->changeClassification($command->classificationId, $command->regex->value, $command->priority);
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveClassificationCommand::class, static function (\Zieren\WYT\Application\Command\RemoveClassificationCommand $command) use ($classificationManagementService): void {
                $classificationManagementService->removeClassification($command->classificationId);
            });

            $bus->register(\Zieren\WYT\Application\Command\AddLimitCommand::class, static function (\Zieren\WYT\Application\Command\AddLimitCommand $command) use ($limitManagementService): void {
                $limitManagementService->addLimit($command->userId, $command->limitName->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\RenameLimitCommand::class, static function (\Zieren\WYT\Application\Command\RenameLimitCommand $command) use ($limitManagementService): void {
                $limitManagementService->renameLimit($command->userId, $command->limitId, $command->limitName->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveLimitCommand::class, static function (\Zieren\WYT\Application\Command\RemoveLimitCommand $command) use ($limitManagementService): void {
                $limitManagementService->removeLimit($command->userId, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\SetLimitConfigCommand::class, static function (\Zieren\WYT\Application\Command\SetLimitConfigCommand $command) use ($limitManagementService): void {
                $limitManagementService->setLimitConfig($command->userId, $command->limitId, $command->key, $command->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\ClearLimitConfigCommand::class, static function (\Zieren\WYT\Application\Command\ClearLimitConfigCommand $command) use ($limitManagementService): void {
                $limitManagementService->clearLimitConfig($command->userId, $command->limitId, $command->key);
            });

            $bus->register(\Zieren\WYT\Application\Command\AddMappingCommand::class, static function (\Zieren\WYT\Application\Command\AddMappingCommand $command) use ($mappingManagementService): void {
                $mappingManagementService->addMapping($command->classId, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveMappingCommand::class, static function (\Zieren\WYT\Application\Command\RemoveMappingCommand $command) use ($mappingManagementService): void {
                $mappingManagementService->removeMapping($command->classId, $command->limitId);
            });

            $bus->register(\Zieren\WYT\Application\Command\SetActivityMinutesCommand::class, static function (\Zieren\WYT\Application\Command\SetActivityMinutesCommand $command) use ($activityMinutesService): void {
                $activityMinutesService->set($command->userId, $command->classId, $command->minutes?->value);
            });

            $bus->register(\Zieren\WYT\Application\Command\SetOverrideMinutesCommand::class, static function (\Zieren\WYT\Application\Command\SetOverrideMinutesCommand $command) use ($overrideManagementService): void {
                $overrideManagementService->setMinutes($command->userId, $command->date, $command->limitId, $command->minutes->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\SetOverrideSlotsCommand::class, static function (\Zieren\WYT\Application\Command\SetOverrideSlotsCommand $command) use ($overrideManagementService): void {
                $overrideManagementService->setSlots($command->userId, $command->date, $command->limitId, $command->slots->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\UnlockOverrideCommand::class, static function (\Zieren\WYT\Application\Command\UnlockOverrideCommand $command) use ($overrideManagementService): void {
                $overrideManagementService->unlock($command->userId, $command->date, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\GrantMinutesCommand::class, static function (\Zieren\WYT\Application\Command\GrantMinutesCommand $command) use ($minutesGrantService): void {
                $minutesGrantService->grant($command->userId, $command->limitId, $command->minutes);
            });
            $bus->register(\Zieren\WYT\Application\Command\ClearOverridesCommand::class, static function (\Zieren\WYT\Application\Command\ClearOverridesCommand $command) use ($overrideManagementService): void {
                $overrideManagementService->clearOverrides($command->userId, $command->date, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\QuickBlockCommand::class, static function (\Zieren\WYT\Application\Command\QuickBlockCommand $command) use ($clock, $transactions, $overrideManagementService, $limitManagementService): void {
                // Forever also zeroes today: a day override (a grant, for one) always wins over minutes_day.
                // Both writes are applied or none.
                $transactions->run(function () use ($command, $clock, $overrideManagementService, $limitManagementService): void {
                    if ($command->duration === 'forever') {
                        $limitManagementService->setLimitConfig($command->userId, $command->limitId, 'minutes_day', '0');
                    }
                    $today = $clock->now()->format('Y-m-d');
                    $overrideManagementService->setMinutes($command->userId, $today, $command->limitId, 0);
                });
            });

            $bus->register(\Zieren\WYT\Application\Command\SetUserConfigCommand::class, static function (\Zieren\WYT\Application\Command\SetUserConfigCommand $command) use ($configManagementService): void {
                $configManagementService->setUserConfig($command->userId, $command->key, $command->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\ClearUserConfigCommand::class, static function (\Zieren\WYT\Application\Command\ClearUserConfigCommand $command) use ($configManagementService): void {
                $configManagementService->clearUserConfig($command->userId, $command->key);
            });
            $bus->register(\Zieren\WYT\Application\Command\SetGlobalConfigCommand::class, static function (\Zieren\WYT\Application\Command\SetGlobalConfigCommand $command) use ($configManagementService): void {
                $configManagementService->setGlobalConfig($command->key, $command->value);
            });
            $bus->register(\Zieren\WYT\Application\Command\ClearGlobalConfigCommand::class, static function (\Zieren\WYT\Application\Command\ClearGlobalConfigCommand $command) use ($configManagementService): void {
                $configManagementService->clearGlobalConfig($command->key);
            });

            // Block and allow lists of sites and apps are config entries (global or per child).
            $bus->register(\Zieren\WYT\Application\Command\AddAccessRuleCommand::class, static function (\Zieren\WYT\Application\Command\AddAccessRuleCommand $command) use ($configManagementService): void {
                if ($command->userId === null) {
                    $configManagementService->setGlobalConfig($command->rule->configKey(), $command->rule->storedValue());
                } else {
                    $configManagementService->setUserConfig($command->userId, $command->rule->configKey(), $command->rule->storedValue());
                }
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveAccessRuleCommand::class, static function (\Zieren\WYT\Application\Command\RemoveAccessRuleCommand $command) use ($configManagementService): void {
                if (preg_match('/^(block|allow|except)_(site|app)_[0-9a-f]{8}$/', $command->key) !== 1) {
                    throw new \InvalidArgumentException('That is not an entry of a block or allow list.');
                }
                if ($command->userId === null) {
                    $configManagementService->clearGlobalConfig($command->key);
                } else {
                    $configManagementService->clearUserConfig($command->userId, $command->key);
                }
            });

            $bus->register(\Zieren\WYT\Application\Command\AddUserCommand::class, static function (\Zieren\WYT\Application\Command\AddUserCommand $command) use ($userManagementService): void {
                $userManagementService->addUser($command->userId);
            });
            $bus->register(\Zieren\WYT\Application\Command\RenameUserCommand::class, static function (\Zieren\WYT\Application\Command\RenameUserCommand $command) use ($userManagementService): void {
                $userManagementService->renameUser($command->userId, $command->newId);
            });
            $bus->register(\Zieren\WYT\Application\Command\DismissClientErrorCommand::class, static function (\Zieren\WYT\Application\Command\DismissClientErrorCommand $command) use ($userManagementService): void {
                $userManagementService->dismissError($command->userId);
            });
            $bus->register(\Zieren\WYT\Application\Command\RemoveUserCommand::class, static function (\Zieren\WYT\Application\Command\RemoveUserCommand $command) use ($userManagementService): void {
                $userManagementService->removeUser($command->userId);
            });

            $bus->register(\Zieren\WYT\Application\Command\CreateRuleFromTitleCommand::class, static function (\Zieren\WYT\Application\Command\CreateRuleFromTitleCommand $command) use ($ruleFromActivityService): void {
                $ruleFromActivityService->createRuleFromTitle($command->className, $command->priority, $command->title, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\CreateRuleFromSuggestionCommand::class, static function (\Zieren\WYT\Application\Command\CreateRuleFromSuggestionCommand $command) use ($ruleFromActivityService): void {
                $ruleFromActivityService->createRuleFromPattern($command->className->value, $command->priority, $command->pattern->value, $command->limitId);
            });
            $bus->register(\Zieren\WYT\Application\Command\BlockTitleCommand::class, static function (\Zieren\WYT\Application\Command\BlockTitleCommand $command) use ($ruleFromActivityService): void {
                $ruleFromActivityService->blockTitle($command->userId, $command->title);
            });

            $bus->register(\Zieren\WYT\Application\Command\PruneCommand::class, static function (\Zieren\WYT\Application\Command\PruneCommand $command) use ($pruningService, $retentionService): void {
                $pruningService->prune($command->date);
                $retentionService->recordPrune($command->date);
            });
            $bus->register(\Zieren\WYT\Application\Command\SetRetentionCommand::class, static function (\Zieren\WYT\Application\Command\SetRetentionCommand $command) use ($retentionService): void {
                $retentionService->setRetentionDays($command->days);
            });

            $bus->register(\Zieren\WYT\Application\Command\LoginCommand::class, $loginHandler(...));
            $bus->register(
                \Zieren\WYT\Application\Command\CreateFirstParentCommand::class,
                $createFirstParentHandler(...)
            );
            $bus->register(\Zieren\WYT\Application\Command\AddDeviceCommand::class, $addDeviceHandler(...));
            $bus->register(\Zieren\WYT\Application\Command\RevokeDeviceCommand::class, $revokeDeviceHandler(...));
            $bus->register(
                \Zieren\WYT\Application\Command\ApproveClientUpdateCommand::class,
                $approveClientUpdateHandler(...)
            );
            $bus->register(
                \Zieren\WYT\Application\Command\IssueUninstallCodeCommand::class,
                $issueUninstallCodeHandler(...)
            );
            $bus->register(
                \Zieren\WYT\Application\Command\AssignDeviceAccountCommand::class,
                $deviceAccountHandler->assign(...)
            );
            $bus->register(
                \Zieren\WYT\Application\Command\MarkDeviceAccountUntrackedCommand::class,
                $deviceAccountHandler->untrack(...)
            );
            $bus->register(
                \Zieren\WYT\Application\Command\UnassignDeviceAccountCommand::class,
                $deviceAccountHandler->unassign(...)
            );

            $bus->register(\Zieren\WYT\Application\Command\CreateParentTokenCommand::class, $parentTokenHandler->create(...));
            $bus->register(\Zieren\WYT\Application\Command\RevokeParentTokenCommand::class, $parentTokenHandler->revoke(...));

            $bus->register(\Zieren\WYT\Application\Command\EvaluateAlertsCommand::class, $alertEvaluator(...));
            $bus->register(\Zieren\WYT\Application\Command\AcknowledgeAlertCommand::class, $alertCommandHandler->acknowledge(...));
            $bus->register(\Zieren\WYT\Application\Command\SetAlertRulesCommand::class, $alertCommandHandler->setRules(...));
            $bus->register(\Zieren\WYT\Application\Command\ApproveTimeRequestCommand::class, static function (\Zieren\WYT\Application\Command\ApproveTimeRequestCommand $command) use ($timeRequestService): void {
                $timeRequestService->approve($command->alertId, $command->minutes);
            });

            // Every successful command is recorded in the parent activity log, in this one place.
            return new \Zieren\WYT\Application\Audit\AuditingCommandBus(
                $bus,
                $auditLogger,
                new \Zieren\WYT\Application\Audit\CommandAuditFormatter(),
                $parentSession,
                $clock,
                $logger,
                $tokenIdentity
            );
        }),

    // Windows client installer dropped into CLIENT_MSI_DIR by the operator; empty = feature off.
    \Zieren\WYT\Application\Service\ClientPackageService::class => static function (
        EnvironmentConfig $config
    ): \Zieren\WYT\Application\Service\ClientPackageService {
        return new \Zieren\WYT\Application\Service\ClientPackageService(
            rtrim($config->getString('CLIENT_MSI_DIR') ?? '', '/\\'),
            ($config->getString('TWIG_CACHE_DIR') ?: sys_get_temp_dir() . '/wyt') . '/client-msi-hash.json'
        );
    },

    // PHP-DI skips optional constructor parameters, so the optional collaborators are named here.
    \Zieren\WYT\Application\Action\PostDeviceAction::class =>
        \DI\autowire()
            ->constructorParameter('packages', get(\Zieren\WYT\Application\Service\ClientPackageService::class)),

    \Zieren\WYT\Application\Action\GetIndex::class =>
        \DI\autowire(\Zieren\WYT\Application\Action\GetIndex::class)
            ->constructorParameter('retention', get(\Zieren\WYT\Application\Service\Contract\RetentionServiceInterface::class))
            ->constructorParameter('clientConfigService', get(\Zieren\WYT\Application\Service\ClientConfigService::class))
            ->constructorParameter('auditLog', get(\Zieren\WYT\Domain\Audit\AuditLogQuery::class))
            ->constructorParameter('deviceList', get(\Zieren\WYT\Application\Query\DeviceListQuery::class))
            ->constructorParameter('clientPackages', get(\Zieren\WYT\Application\Service\ClientPackageService::class)),

    \Zieren\WYT\Infrastructure\Persistence\PdoAuditLog::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoAuditLog::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),
    \Zieren\WYT\Domain\Audit\AuditLogger::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoAuditLog::class),
    \Zieren\WYT\Domain\Audit\AuditLogQuery::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\PdoAuditLog::class),

    \Zieren\WYT\Domain\Repository\ParentRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoParentRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\ParentTokenRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoParentTokenRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    \Zieren\WYT\Domain\Repository\LoginAttemptRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoLoginAttemptRepository::class)
            ->constructor(get(\Zieren\WYT\Infrastructure\Persistence\Connection::class)),

    // LOGIN_MAX_FAILURES failures within LOGIN_LOCKOUT_SECONDS lock a username+IP out.
    \Zieren\WYT\Application\Service\LoginThrottle::class =>
        static function (
            \Zieren\WYT\Domain\Repository\LoginAttemptRepositoryInterface $attempts,
            \Zieren\WYT\Domain\Clock $clock,
            EnvironmentConfig $config
        ): \Zieren\WYT\Application\Service\LoginThrottle {
            return new \Zieren\WYT\Application\Service\LoginThrottle(
                $attempts,
                $clock,
                $config->getPositiveInt('LOGIN_MAX_FAILURES', \Zieren\WYT\Application\Service\LoginThrottle::DEFAULT_MAX_FAILURES),
                $config->getPositiveInt('LOGIN_LOCKOUT_SECONDS', \Zieren\WYT\Application\Service\LoginThrottle::DEFAULT_WINDOW_SECONDS)
            );
        },

    \Zieren\WYT\Domain\Security\PasswordHasherInterface::class =>
        create(\Zieren\WYT\Infrastructure\Security\PasswordHasher::class),

    \Zieren\WYT\Infrastructure\Persistence\DatabaseSessionHandler::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\DatabaseSessionHandler::class)
            ->constructor(
                get(\Zieren\WYT\Infrastructure\Persistence\Connection::class),
                get(\Zieren\WYT\Domain\Clock::class),
                \Zieren\WYT\Infrastructure\Http\NativeParentSession::LIFETIME_SECONDS
            ),

    \Zieren\WYT\Domain\Repository\SessionPruningInterface::class =>
        get(\Zieren\WYT\Infrastructure\Persistence\DatabaseSessionHandler::class),

    \Zieren\WYT\Application\Service\Contract\ParentSessionInterface::class =>
        static function (\Psr\Container\ContainerInterface $container) {
            $handler = $container->get('session.driver') === 'database'
                ? $container->get(\Zieren\WYT\Infrastructure\Persistence\DatabaseSessionHandler::class)
                : null;
            return new \Zieren\WYT\Infrastructure\Http\NativeParentSession($handler);
        },

    \Zieren\WYT\Application\Command\CreateFirstParentHandler::class =>
        create(\Zieren\WYT\Application\Command\CreateFirstParentHandler::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ParentRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Security\PasswordHasherInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\ParentSessionInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Application\Command\LoginHandler::class =>
        create(\Zieren\WYT\Application\Command\LoginHandler::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\ParentRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Security\PasswordHasherInterface::class),
                get(\Zieren\WYT\Application\Service\Contract\ParentSessionInterface::class)
            ),

    // One object is the Twig global and the middleware that makes it forget between requests.
    \Zieren\WYT\Infrastructure\Http\AlertBanner::class =>
        static fn (\Psr\Container\ContainerInterface $c) => new \Zieren\WYT\Infrastructure\Http\AlertBanner(
            // Lazy: Twig is also built for the login page and the report mail, which need no API.
            static fn (): \Zieren\WYT\Application\Api\ParentApi => $c->get(\Zieren\WYT\Application\Api\ParentApi::class)
        ),

    \Zieren\WYT\Application\Api\ParentApi::class =>
        get(\Zieren\WYT\Application\Api\LocalParentApi::class),

    \Zieren\WYT\Application\Api\Action\ActionCatalogue::class =>
        create(\Zieren\WYT\Application\Api\Action\ActionCatalogue::class)
            ->constructor(get(\Zieren\WYT\Domain\Clock::class)),

    \Zieren\WYT\Application\Command\FormCommandFactory::class =>
        create(\Zieren\WYT\Application\Command\FormCommandFactory::class)
            ->constructor(get(\Zieren\WYT\Application\Api\Action\ActionCatalogue::class)),
];
