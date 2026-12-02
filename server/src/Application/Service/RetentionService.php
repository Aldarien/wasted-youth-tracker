<?php

namespace Zieren\WYT\Application\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

/**
 * Stores the retention policy and the last prune result in global config.
 */
class RetentionService implements RetentionServiceInterface
{
    public const KEY_DAYS = 'retention.days';
    public const KEY_LAST_RUN = 'retention.last_run_at';
    public const KEY_LAST_CUTOFF = 'retention.last_cutoff';
    public const MAX_DAYS = 3650;

    public function __construct(
        private readonly ConfigRepositoryInterface $config,
        private readonly Clock $clock
    ) {
    }

    public function getStatus(): RetentionStatus
    {
        $days = $this->config->getGlobalInt(self::KEY_DAYS);
        $next = $days === null ? null : $this->clock->now()->modify("-{$days} days");

        return new RetentionStatus(
            $days,
            $next,
            $this->readTimestamp(self::KEY_LAST_RUN),
            $this->readTimestamp(self::KEY_LAST_CUTOFF)
        );
    }

    public function setRetentionDays(?int $days): void
    {
        if ($days === null) {
            $this->config->clearGlobalConfig(self::KEY_DAYS);
            return;
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('Retention must be between 1 and ' . self::MAX_DAYS . ' days');
        }
        $this->config->setGlobalConfig(self::KEY_DAYS, (string) $days);
    }

    public function recordPrune(DateTimeImmutable $cutoff): void
    {
        $this->config->setGlobalConfig(self::KEY_LAST_RUN, (string) $this->clock->now()->getTimestamp());
        $this->config->setGlobalConfig(self::KEY_LAST_CUTOFF, (string) $cutoff->getTimestamp());
    }

    private function readTimestamp(string $key): ?DateTimeImmutable
    {
        $value = $this->config->getGlobalInt($key);
        return $value === null ? null : (new DateTimeImmutable('@' . $value))->setTimezone($this->clock->now()->getTimezone());
    }
}
