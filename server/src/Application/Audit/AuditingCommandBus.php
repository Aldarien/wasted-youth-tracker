<?php

namespace Zieren\WYT\Application\Audit;

use Psr\Log\LoggerInterface;
use Throwable;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\LoginCommand;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;

/**
 * Decorates the CommandBus: every command that handled successfully is written to the audit log,
 * in this one place. Failed commands change nothing and are not recorded. Sign-in attempts are
 * not state changes (failures are tracked by the login throttle) and are skipped.
 */
final class AuditingCommandBus extends CommandBus
{
    /** @var list<class-string<Command>> */
    private const NOT_AUDITED = [LoginCommand::class, \Zieren\WYT\Application\Command\EvaluateAlertsCommand::class];

    public function __construct(
        private readonly CommandBus $inner,
        private readonly AuditLogger $audit,
        private readonly CommandAuditFormatter $formatter,
        private readonly ParentSessionInterface $session,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly TokenIdentity $identity
    ) {
    }

    public function register(string $commandClass, callable $handler): void
    {
        $this->inner->register($commandClass, $handler);
    }

    public function hasHandler(string $commandClass): bool
    {
        return $this->inner->hasHandler($commandClass);
    }

    public function dispatch(Command $command): void
    {
        $this->inner->dispatch($command);
        if (in_array($command::class, self::NOT_AUDITED, true)) {
            return;
        }
        try {
            $described = $this->formatter->describe($command);
            $token = $this->identity->get();
            $this->audit->record(
                $token !== null ? $token->parentId : $this->session->parentId(),
                $this->formatter->action($command),
                $described['subject'],
                $described['detail'],
                $this->clock->now()->getTimestamp(),
                $token?->id
            );
        } catch (Throwable $exception) {
            // The change is already applied; losing the audit line must not turn it into a 500.
            $this->logger->error('Failed to write audit log entry', [
                'command' => $command::class,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
