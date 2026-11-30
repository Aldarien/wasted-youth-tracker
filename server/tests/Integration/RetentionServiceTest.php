<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use InvalidArgumentException;
use Zieren\WYT\Application\Command\FormCommandFactory;
use Zieren\WYT\Application\Command\SetRetentionCommand;
use Zieren\WYT\Application\Service\RetentionService;
use Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository;

final class RetentionServiceTest extends IntegrationTestCase
{
    private function service(int $ts = 1_000_000): RetentionService
    {
        return new RetentionService(
            new PdoConfigRepository($this->connection),
            new \Zieren\WYT\Infrastructure\Clock\FrozenClock(new DateTimeImmutable('@' . $ts))
        );
    }

    public function testDefaultsToNoPolicyAndNoPrune(): void
    {
        $status = $this->service()->getStatus();
        $this->assertNull($status->days);
        $this->assertNull($status->nextCutoff);
        $this->assertNull($status->lastRunAt);
    }

    public function testSetRetentionPersistsAndComputesNextCutoff(): void
    {
        $service = $this->service(1_000_000);
        $service->setRetentionDays(30);

        $status = $service->getStatus();
        $this->assertSame(30, $status->days);
        $this->assertSame(1_000_000 - 30 * 86400, $status->nextCutoff?->getTimestamp());
    }

    public function testNullClearsPolicy(): void
    {
        $service = $this->service();
        $service->setRetentionDays(30);
        $service->setRetentionDays(null);
        $this->assertNull($service->getStatus()->days);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDays')]
    public function testRejectsOutOfRange(int $days): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->setRetentionDays($days);
    }

    public static function invalidDays(): array
    {
        return [[0], [-5], [3651]];
    }

    public function testRecordPruneStoresLastResult(): void
    {
        $service = $this->service(2_000_000);
        $service->recordPrune(new DateTimeImmutable('@1500000'));

        $status = $service->getStatus();
        $this->assertSame(2_000_000, $status->lastRunAt?->getTimestamp());
        $this->assertSame(1_500_000, $status->lastCutoff?->getTimestamp());
    }

    public function testFormFactoryBuildsSetRetentionCommand(): void
    {
        $factory = new FormCommandFactory();
        $command = $factory->create(['setRetention' => 'Save', 'retentionDays' => '14']);
        $this->assertInstanceOf(SetRetentionCommand::class, $command);
        $this->assertSame(14, $command->days);

        $cleared = $factory->create(['setRetention' => 'Save', 'retentionDays' => '']);
        $this->assertInstanceOf(SetRetentionCommand::class, $cleared);
        $this->assertNull($cleared->days);
    }

    public function testFormFactoryRejectsNonNumericDays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FormCommandFactory())->create(['setRetention' => 'Save', 'retentionDays' => 'abc']);
    }
}
