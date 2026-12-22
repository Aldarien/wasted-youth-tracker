<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\GrantMinutesCommand;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\MinutesGrantService;
use Zieren\WYT\Application\Service\OverrideManagementService;
use Zieren\WYT\Application\Service\RxService;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\LimitOverlapQueryInterface;
use Zieren\WYT\Domain\Repository\LimitRepositoryInterface;
use Zieren\WYT\Domain\Repository\OverrideRepositoryInterface;
use Zieren\WYT\Domain\Repository\TransactionManagerInterface;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

/** "N more minutes today": the same rules for the parent's grant and for approving a request. */
final class GrantMinutesTest extends WebTestCase
{
    private const NOON = '2026-12-12 12:00:00';
    private const TODAY = '2026-12-12';

    private \DI\Container $container;
    private FrozenClock $clock;
    private CommandBus $bus;
    private ConfigRepositoryInterface $config;
    private AlertRepositoryInterface $alerts;
    private int $limitId;

    protected function setUp(): void
    {
        parent::setUp();
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $this->container = $container;
        $this->clock = new FrozenClock(new DateTimeImmutable(self::NOON));
        $container->set(Clock::class, $this->clock);
        $users = $container->get(UserManagementServiceInterface::class);
        $users->addUser('kevin');
        $users->addUser('lena');
        $this->bus = $container->get(CommandBus::class);
        $this->config = $container->get(ConfigRepositoryInterface::class);
        $this->alerts = $container->get(AlertRepositoryInterface::class);
        $this->limitId = $container->get(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
    }

    /** @return list<array<string, mixed>> */
    private function overrideRows(int $limitId): array
    {
        return $this->connection->query(
            'SELECT minutes, slots, unlocked FROM overrides WHERE user = %s AND limit_id = %i AND date = %s',
            'kevin',
            $limitId,
            self::TODAY
        );
    }

    private function spend(int $minutes): void
    {
        $rx = $this->container->get(RxService::class);
        $rx->handle('kevin', '', ['Game']);
        for ($i = 0; $i < $minutes * 2; $i++) {
            $this->clock->advance(30);
            $rx->handle('kevin', '', ['Game']);
        }
    }

    private function grant(int $minutes, ?int $limitId = null): void
    {
        $this->bus->dispatch(new GrantMinutesCommand('kevin', $limitId ?? $this->limitId, $minutes));
    }

    public function testTheMinutesComeOnTopOfTheDailyAllowance(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');

        $this->grant(30);

        $rows = $this->overrideRows($this->limitId);
        $this->assertCount(1, $rows);
        $this->assertSame(90, (int) $rows[0]['minutes']);
    }

    public function testOnceTheAllowanceIsUsedUpTheMinutesAreWhatIsLeft(): void
    {
        $totalLimit = $this->container->get(LimitRepositoryInterface::class)->findTotalLimitForUser('kevin');
        $this->assertNotNull($totalLimit);
        $this->config->setLimitConfig($totalLimit->id, 'minutes_day', '60');
        $this->spend(70);

        $this->grant(10, $totalLimit->id);

        $this->assertSame(80, (int) $this->overrideRows($totalLimit->id)[0]['minutes']);
    }

    public function testALimitWithTimeWindowsOutsideTheHoursGetsAWindowFromNow(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->config->setLimitConfig($this->limitId, 'times', '17:00-19:00');

        $this->grant(15);

        $this->assertSame('12:00-12:15, 17:00-19:00', $this->overrideRows($this->limitId)[0]['slots']);
    }

    public function testALimitWithoutTimeWindowsGetsNoWindow(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');

        $this->grant(15);

        $this->assertNull($this->overrideRows($this->limitId)[0]['slots']);
    }

    public function testALockedLimitIsUnlockedForToday(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->config->setLimitConfig($this->limitId, 'locked', '1');

        $this->grant(15);

        $this->assertSame(1, (int) $this->overrideRows($this->limitId)[0]['unlocked']);
    }

    public function testAfterBlockNowTheGrantTakesTheBlockAway(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->bus->dispatch(new \Zieren\WYT\Application\Command\QuickBlockCommand('kevin', $this->limitId, 'now'));
        $this->assertSame(0, (int) $this->overrideRows($this->limitId)[0]['minutes']);

        $this->grant(20);

        $this->assertSame(20, (int) $this->overrideRows($this->limitId)[0]['minutes']);
    }

    public function testALimitWithNoDailyMinutesIsRefusedAndNothingIsWritten(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That limit has no daily minutes, so more minutes would restrict it. Set its daily minutes first.');
        try {
            $this->grant(15);
        } finally {
            $this->assertSame([], $this->overrideRows($this->limitId));
        }
    }

    /** @return array<string, array{int}> */
    public static function badMinutes(): array
    {
        return ['zero' => [0], 'one over' => [241], 'negative' => [-5]];
    }

    #[DataProvider('badMinutes')]
    public function testMinutesOutsideOneTo240AreRefusedAndNothingIsWritten(int $minutes): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        try {
            $this->grant($minutes);
            $this->fail('Expected the minutes to be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Give between 1 and 240 minutes.', $e->getMessage());
        }
        $this->assertSame([], $this->overrideRows($this->limitId));
    }

    public function testTheBoundsThemselvesAreAccepted(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');

        $this->grant(1);
        $this->assertSame(61, (int) $this->overrideRows($this->limitId)[0]['minutes']);
        $this->grant(240);
        $this->assertSame(301, (int) $this->overrideRows($this->limitId)[0]['minutes']);
    }

    public function testAnotherChildsLimitIsNotFoundEvenWhenItHasNoDailyMinutes(): void
    {
        $lenasLimit = $this->container->get(LimitManagementServiceInterface::class)->addLimit('lena', 'Games');

        try {
            $this->grant(15, $lenasLimit);
            $this->fail('Expected LimitNotOwnedByUserException.');
        } catch (LimitNotOwnedByUserException) {
        }
        $this->config->setLimitConfig($lenasLimit, 'minutes_day', '60');
        try {
            $this->grant(15, $lenasLimit);
            $this->fail('Expected LimitNotOwnedByUserException.');
        } catch (LimitNotOwnedByUserException) {
        }
        $this->assertSame([], $this->overrideRows($lenasLimit));
        $this->assertSame(
            [],
            $this->connection->query('SELECT * FROM overrides WHERE limit_id = %i', $lenasLimit)
        );
    }

    public function testALimitThatDoesNotExistIsNotFound(): void
    {
        $this->expectException(LimitNotOwnedByUserException::class);

        $this->grant(15, 99999);
    }

    public function testTheServiceTakesTodayFromTheClock(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->clock->advance(86400);

        $this->container->get(MinutesGrantService::class)->grant('kevin', $this->limitId, 10);

        $rows = $this->connection->query('SELECT date FROM overrides WHERE user = %s AND limit_id = %i', 'kevin', $this->limitId);
        $this->assertSame('2026-12-13', $rows[0]['date']);
    }

    private function openRequestFor(int $limitId): int
    {
        $this->alerts->raise(new Alert(
            null,
            AlertType::TimeRequest,
            'time_request:kevin:' . $limitId . ':1',
            'kevin asks for more time',
            $this->clock->now()->getTimestamp()
        ));
        return (int) $this->alerts->unacknowledged()[0]->id;
    }

    public function testApprovingARequestOnALockedLimitUnlocksIt(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->config->setLimitConfig($this->limitId, 'locked', '1');
        $alertId = $this->openRequestFor($this->limitId);

        $this->bus->dispatch(new ApproveTimeRequestCommand($alertId, 15));

        $this->assertSame(1, (int) $this->overrideRows($this->limitId)[0]['unlocked']);
        $this->assertSame([], $this->alerts->unacknowledged());
    }

    public function testApprovingARequestOnALimitWithNoDailyMinutesIsRefusedAndTheAlertStaysOpen(): void
    {
        $alertId = $this->openRequestFor($this->limitId);

        try {
            $this->bus->dispatch(new ApproveTimeRequestCommand($alertId, 15));
            $this->fail('Expected the approval to be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('has no daily minutes', $e->getMessage());
        }

        $this->assertSame([], $this->overrideRows($this->limitId));
        $open = $this->alerts->unacknowledged();
        $this->assertCount(1, $open);
        $this->assertSame($alertId, $open[0]->id);
    }

    public function testApprovingARequestWhoseLimitIsGoneSaysSoAndLeavesTheAlertOpen(): void
    {
        $alertId = $this->openRequestFor(99999);

        try {
            $this->bus->dispatch(new ApproveTimeRequestCommand($alertId, 15));
            $this->fail('Expected the approval to be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The time limit of this request no longer exists.', $e->getMessage());
        }
        $this->assertCount(1, $this->alerts->unacknowledged());
    }

    public function testAFailureInALaterWriteLeavesNothingApplied(): void
    {
        $this->config->setLimitConfig($this->limitId, 'minutes_day', '60');
        $this->config->setLimitConfig($this->limitId, 'times', '17:00-19:00');
        $overrides = $this->container->get(OverrideManagementService::class);
        $this->assertInstanceOf(OverrideManagementService::class, $overrides);
        // Windows are written last: the unlock and the minutes before it must be taken back.
        $failing = new class (
            $this->container->get(OverrideRepositoryInterface::class),
            $this->container->get(LimitRepositoryInterface::class),
            $this->container->get(LimitOverlapQueryInterface::class),
            $this->container->get(SlotParser::class)
        ) extends OverrideManagementService {
            public function setSlots(string $userId, string $date, int $limitId, string $slots): array
            {
                throw new \RuntimeException('the database went away');
            }
        };
        $service = new MinutesGrantService(
            $this->container->get(RxService::class),
            $failing,
            $this->clock,
            $this->container->get(SlotParser::class),
            $this->container->get(TransactionManagerInterface::class)
        );

        try {
            $service->grant('kevin', $this->limitId, 15);
            $this->fail('Expected the failure to come through.');
        } catch (\RuntimeException $e) {
            $this->assertSame('the database went away', $e->getMessage());
        }

        $this->assertSame([], $this->overrideRows($this->limitId));
    }
}
