<?php

// Weekly report (P4-1), alerts (P4-2) and the email channel they share.

use function DI\create;
use function DI\get;
use Psr\Log\LoggerInterface;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\I18n\Preferences;
use Zieren\WYT\Infrastructure\Mail\MailSettings;
use Zieren\WYT\Infrastructure\Persistence\Connection;
use Zieren\WYT\Infrastructure\Push\NtfyPushSender;
use Zieren\WYT\Infrastructure\Push\NtfySettings;

return [
    // null when email is not configured (SMTP_HOST, MAIL_FROM, MAIL_TO); see .env.example.
    'mail.settings' => static fn (EnvironmentConfig $config): ?MailSettings => MailSettings::fromConfig($config),

    \Zieren\WYT\Domain\Notification\EmailSender::class => static function (\Psr\Container\ContainerInterface $c) {
        $settings = $c->get('mail.settings');
        if (!$settings instanceof MailSettings) {
            throw new \RuntimeException('Email is not configured: set SMTP_HOST, MAIL_FROM and MAIL_TO.');
        }
        return new \Zieren\WYT\Infrastructure\Mail\SmtpEmailSender($settings);
    },

    // null when ntfy is not configured (NTFY_URL); see .env.example.
    'ntfy.settings' => static fn (EnvironmentConfig $config): ?NtfySettings => NtfySettings::fromConfig($config),

    \Zieren\WYT\Domain\Notification\PushSender::class => static function (\Psr\Container\ContainerInterface $c) {
        $settings = $c->get('ntfy.settings');
        if (!$settings instanceof NtfySettings) {
            throw new \RuntimeException('ntfy is not configured: set NTFY_URL.');
        }
        return new NtfyPushSender($settings);
    },

    \Zieren\WYT\Application\Service\AlertNotificationRunner::class => static function (\Psr\Container\ContainerInterface $c) {
        $ntfy = $c->get('ntfy.settings');
        return new \Zieren\WYT\Application\Service\AlertNotificationRunner(
            $c->get('mail.settings') === null ? null : $c->get(\Zieren\WYT\Application\Service\AlertEmailDispatcher::class),
            $ntfy instanceof NtfySettings
                ? new \Zieren\WYT\Application\Service\AlertNtfyDispatcher(
                    $c->get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
                    $c->get(\Zieren\WYT\Domain\Notification\PushSender::class),
                    $c->get(\Zieren\WYT\Domain\Clock::class),
                    $c->get(LoggerInterface::class),
                    $ntfy->priority,
                    $c->get(Preferences::class)
                )
                : null
        );
    },

    \Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoAlertRepository::class)
            ->constructor(get(Connection::class)),

    \Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface::class =>
        create(\Zieren\WYT\Infrastructure\Persistence\PdoReportQueryRepository::class)
            ->constructor(get(Connection::class)),

    \Zieren\WYT\Application\Report\WeeklyReportQuery::class =>
        create(\Zieren\WYT\Application\Report\WeeklyReportQuery::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Domain\Repository\UserRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface::class)
            ),

    \Zieren\WYT\Application\Report\WeeklyReportMailer::class => static function (\Psr\Container\ContainerInterface $c) {
        $settings = $c->get('mail.settings');
        if (!$settings instanceof MailSettings) {
            throw new \RuntimeException('Email is not configured: set SMTP_HOST, MAIL_FROM and MAIL_TO.');
        }
        return new \Zieren\WYT\Application\Report\WeeklyReportMailer(
            $c->get(\Zieren\WYT\Application\Report\WeeklyReportQuery::class),
            $c->get(\Slim\Views\Twig::class),
            $c->get(\Zieren\WYT\Domain\Notification\EmailSender::class),
            $settings->to,
            $c->get(Preferences::class)
        );
    },

    // Email and/or ntfy, whichever is configured (neither is fine: the job then only logs).
    \Zieren\WYT\Application\Report\WeeklyReportNotifier::class => static function (\Psr\Container\ContainerInterface $c) {
        $ntfy = $c->get('ntfy.settings');
        return new \Zieren\WYT\Application\Report\WeeklyReportNotifier(
            $c->get(\Zieren\WYT\Application\Report\WeeklyReportQuery::class),
            $c->get('mail.settings') === null ? null : $c->get(\Zieren\WYT\Application\Report\WeeklyReportMailer::class),
            $ntfy instanceof NtfySettings ? $c->get(\Zieren\WYT\Domain\Notification\PushSender::class) : null,
            $c->get(LoggerInterface::class),
            $ntfy instanceof NtfySettings ? $ntfy->priority : 3,
            $c->get(Preferences::class)
        );
    },

    \Zieren\WYT\Application\Service\AlertEvaluator::class =>
        create(\Zieren\WYT\Application\Service\AlertEvaluator::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Clock::class),
                get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\DeviceRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ReportQueryRepositoryInterface::class),
                get(LoggerInterface::class),
                get(Preferences::class)
            ),

    // PHP-DI skips optional parameters when autowiring, so the language is named here.
    \Zieren\WYT\Application\Service\TimeRequestService::class =>
        \DI\autowire()->constructorParameter('preferences', get(Preferences::class)),

    \Zieren\WYT\Application\Service\AlertCommandHandler::class =>
        create(\Zieren\WYT\Application\Service\AlertCommandHandler::class)
            ->constructor(
                get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
                get(\Zieren\WYT\Domain\Clock::class)
            ),

    \Zieren\WYT\Application\Service\AlertEmailDispatcher::class => static function (\Psr\Container\ContainerInterface $c) {
        $settings = $c->get('mail.settings');
        if (!$settings instanceof MailSettings) {
            throw new \RuntimeException('Email is not configured: set SMTP_HOST, MAIL_FROM and MAIL_TO.');
        }
        return new \Zieren\WYT\Application\Service\AlertEmailDispatcher(
            $c->get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
            $c->get(\Zieren\WYT\Domain\Notification\EmailSender::class),
            $c->get(\Zieren\WYT\Domain\Clock::class),
            $settings->to,
            $c->get(Preferences::class)
        );
    },

    \Zieren\WYT\Application\Action\GetAlertsAction::class => static fn (\Psr\Container\ContainerInterface $c) =>
        new \Zieren\WYT\Application\Action\GetAlertsAction(
            $c->get(\Slim\Views\Twig::class),
            $c->get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
            $c->get(\Zieren\WYT\Application\Service\AlertEvaluator::class),
            $c->get('mail.settings') !== null
        ),

    \Zieren\WYT\Application\Api\Read\AlertsReader::class => static fn (\Psr\Container\ContainerInterface $c) =>
        new \Zieren\WYT\Application\Api\Read\AlertsReader(
            $c->get(\Zieren\WYT\Domain\Repository\AlertRepositoryInterface::class),
            $c->get(\Zieren\WYT\Application\Service\AlertEvaluator::class),
            $c->get('mail.settings') !== null
        ),
];
