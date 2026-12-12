<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\ClassManagementService;
use Zieren\WYT\Application\Service\ClassificationManagementService;
use Zieren\WYT\Application\Service\ConfigManagementService;
use Zieren\WYT\Application\Service\LimitManagementService;
use Zieren\WYT\Application\Service\MappingManagementService;
use Zieren\WYT\Application\Service\OverrideManagementService;
use Zieren\WYT\Application\Service\PruningService;
use Zieren\WYT\Application\Service\UserManagementService;
use Zieren\WYT\Domain\Exception\InvalidSlotException;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Exception\CannotModifyDefaultClassException;
use Zieren\WYT\Domain\Exception\CannotModifyDefaultClassificationException;
use Zieren\WYT\Domain\Service\ActivityReclassificationService;
use Zieren\WYT\Domain\Service\ClassificationService;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\DatabaseInitializer;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassificationRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoClassLimitMappingRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoConnection;
use Zieren\WYT\Infrastructure\Persistence\PdoLimitRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoOverrideRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoUserRepository;

class AdminServiceIntegrationTest extends TestCase
{
    private PdoConnection $connection;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $logger = new \Psr\Log\NullLogger();
        $this->connection = new PdoConnection(
            $logger,
            TEST_DB_NAME,
            TEST_DB_USER,
            TEST_DB_PASS,
            'latin1',
            TEST_DB_HOST
        );
        $this->connection->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->connection->query(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = %s',
            TEST_DB_NAME
        ) as $row) {
            $this->connection->rawQuery('DROP TABLE `' . $row['table_name'] . '`');
        }
        $this->connection->rawQuery('SET FOREIGN_KEY_CHECKS = 1');

        (new DatabaseInitializer($this->connection))->initialize();
        $this->clock = new FrozenClock(new \DateTimeImmutable('@1000'));
    }

    public function testLimitLifecycle(): void
    {
        $service = $this->createLimitManagementService();
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');

        $limitId = $service->addLimit('u1', 'Games');
        $this->assertGreaterThan(0, $limitId);

        $limits = (new PdoLimitRepository($this->connection))->findByUser('u1');
        $this->assertCount(2, $limits);
        $limitById = (new PdoLimitRepository($this->connection))->findById($limitId);
        $this->assertNotNull($limitById);
        $this->assertSame('Games', $limitById->name);

        $service->renameLimit('u1', $limitId, 'Videos');
        $limitById = (new PdoLimitRepository($this->connection))->findById($limitId);
        $this->assertSame('Videos', $limitById->name);

        $service->removeLimit('u1', $limitId);
        $limits = (new PdoLimitRepository($this->connection))->findByUser('u1');
        $this->assertCount(1, $limits);
    }

    public function testTotalLimitCannotBeRenamedOrRemoved(): void
    {
        $service = $this->createLimitManagementService();
        $userService = $this->createUserManagementService();
        $totalId = $userService->addUser('u1');

        $service->renameLimit('u1', $totalId, 'Hacked');
        $service->removeLimit('u1', $totalId);

        $limit = (new PdoLimitRepository($this->connection))->findById($totalId);
        $this->assertNotNull($limit);
        $this->assertSame('Total', $limit->name);
    }

    public function testTotalLimitNameIsConfigurableViaGlobalConfig(): void
    {
        $configService = $this->createConfigManagementService();
        $userService = $this->createUserManagementService();
        $limitRepository = new PdoLimitRepository($this->connection);

        $configService->setGlobalConfig(Defaults::TOTAL_LIMIT_NAME_CONFIG_KEY, 'Everything');
        $limitId = $userService->addUser('u1');
        $limit = $limitRepository->findById($limitId);
        $this->assertNotNull($limit);
        $this->assertSame('Everything', $limit->name);

        $configService->clearGlobalConfig(Defaults::TOTAL_LIMIT_NAME_CONFIG_KEY);
        $limitId2 = $userService->addUser('u2');
        $limit2 = $limitRepository->findById($limitId2);
        $this->assertNotNull($limit2);
        $this->assertSame(Defaults::TOTAL_LIMIT_NAME, $limit2->name);
    }

    public function testClassLifecycle(): void
    {
        $service = $this->createClassManagementService();
        $classRepository = new PdoClassRepository($this->connection);
        $totalLimitId = $this->createUserManagementService()->addUser('u1');

        $classId = $service->addClass('game');
        $this->assertGreaterThan(1, $classId);
        $classes = $classRepository->findAll();
        $this->assertSame('game', $classes[$classId]->name);
        $this->assertContains(
            $totalLimitId,
            (new PdoClassLimitMappingRepository($this->connection))->findLimitIdsByClass($classId)
        );

        $service->renameClass($classId, 'video');
        $classes = $classRepository->findAll();
        $this->assertSame('video', $classes[$classId]->name);

        $service->removeClass($classId);
        $classes = $classRepository->findAll();
        $this->assertArrayNotHasKey($classId, $classes);
    }

    public function testAnActivityWithHistoryMatchingItsOwnPatternCanBeRemoved(): void
    {
        $classService = $this->createClassManagementService();
        $this->createUserManagementService()->addUser('u1');
        $classId = $classService->addClass('Internet');
        $this->createClassificationManagementService()->addClassification($classId, 1, 'LibreWolf');
        $this->connection->insert('activity', [
            'user' => 'u1', 'seq' => 1, 'from_ts' => 1000, 'to_ts' => 1060, 'class_id' => $classId,
            'title' => 'DuckDuckGo - LibreWolf', 'hostname' => null,
        ]);

        $classService->removeClass($classId);

        $this->assertArrayNotHasKey($classId, (new PdoClassRepository($this->connection))->findAll());
        $row = $this->connection->queryFirstRow('SELECT class_id FROM activity WHERE user = %s', 'u1');
        $this->assertSame(Defaults::DEFAULT_CLASS_ID, (int) $row['class_id'], 'the history falls back to Everything else');
    }

    public function testLegacyTotalLimitTriggersAreRemoved(): void
    {
        $this->createUserManagementService()->addUser('legacy_user');
        $this->connection->rawQuery('
            CREATE TRIGGER `total_limit_legacy_user` AFTER INSERT ON classes
            FOR EACH ROW INSERT INTO mappings (limit_id, class_id) VALUES (1, NEW.id)
        ');

        (new DatabaseInitializer($this->connection))->initialize();

        $triggers = $this->connection->query(
            'SELECT TRIGGER_NAME FROM information_schema.triggers '
            . 'WHERE trigger_schema = %s AND trigger_name = %s',
            TEST_DB_NAME,
            'total_limit_legacy_user'
        );
        $this->assertCount(0, $triggers);
    }

    public function testOrphanedLegacyTotalLimitTriggersAreRemoved(): void
    {
        $this->connection->rawQuery('
            CREATE TRIGGER `total_limit_deleted_user` AFTER INSERT ON classes
            FOR EACH ROW INSERT INTO mappings (limit_id, class_id) VALUES (1, NEW.id)
        ');

        (new DatabaseInitializer($this->connection))->initialize();

        $triggers = $this->connection->query(
            'SELECT TRIGGER_NAME FROM information_schema.triggers '
            . 'WHERE trigger_schema = %s AND trigger_name = %s',
            TEST_DB_NAME,
            'total_limit_deleted_user'
        );
        $this->assertCount(0, $triggers);
    }

    public function testDefaultClassCannotBeRemoved(): void
    {
        $service = $this->createClassManagementService();

        $this->expectException(CannotModifyDefaultClassException::class);
        $service->removeClass(Defaults::DEFAULT_CLASS_ID);
    }

    public function testClassificationLifecycle(): void
    {
        $service = $this->createClassificationManagementService();
        $classificationRepository = new PdoClassificationRepository($this->connection);

        $classId = $this->createClassManagementService()->addClass('game');
        $classificationId = $service->addClassification($classId, 10, 'foo$');
        $this->assertGreaterThan(0, $classificationId);

        $classifications = $classificationRepository->findByClassId($classId);
        $this->assertCount(1, $classifications);
        $this->assertSame('foo$', $classifications[0]->regex);

        $service->changeClassification($classificationId, 'bar$', 20);
        $classifications = $classificationRepository->findByClassId($classId);
        $this->assertSame('bar$', $classifications[0]->regex);
        $this->assertSame(20, $classifications[0]->priority);

        $service->removeClassification($classificationId);
        $this->assertCount(0, $classificationRepository->findByClassId($classId));
    }

    public function testReclassifyUpdatesRecentActivity(): void
    {
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');
        $classService = $this->createClassManagementService();
        $classificationService = $this->createClassificationManagementService();
        $classId = $classService->addClass('game');
        $classificationService->addClassification($classId, 10, 'game$');

        $now = $this->clock->now()->getTimestamp();
        (new PdoActivityRepository($this->connection))->save(new \Zieren\WYT\Domain\Entity\ActivityRecord(
            'u1',
            0,
            $now - 100,
            $now - 50,
            Defaults::DEFAULT_CLASS_ID,
            'game'
        ));

        $classService->reclassify($this->clock->now()->modify('-1 day'));

        $activity = $this->connection->queryFirstRow(
            'SELECT class_id FROM activity WHERE user = %s AND title = %s',
            'u1',
            'game'
        );
        $this->assertSame($classId, (int) $activity['class_id']);
    }

    public function testDefaultClassificationCannotBeRemoved(): void
    {
        $service = $this->createClassificationManagementService();

        $this->expectException(CannotModifyDefaultClassificationException::class);
        $service->removeClassification(Defaults::DEFAULT_CLASSIFICATION_ID);
    }

    public function testAChildWithAValidNameIsAdded(): void
    {
        $service = $this->createUserManagementService();

        $service->addUser(' Ana ');

        $this->assertNotNull((new PdoUserRepository($this->connection))->findById('Ana'));
    }

    public function testAChildNameWithASlashIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A name has 1 to 32 characters and no slash.');

        $this->createUserManagementService()->addUser('a/b');
    }

    public function testAChildNameOf33CharactersIsRefusedAndOf32Accepted(): void
    {
        $service = $this->createUserManagementService();
        $service->addUser(str_repeat('x', 32));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A name has 1 to 32 characters and no slash.');
        $service->addUser(str_repeat('y', 33));
    }

    public function testAChildNameOfSixteenAccentedLettersIsStoredWhole(): void
    {
        $name = str_repeat('é', 16);

        $this->createUserManagementService()->addUser($name);

        $this->assertSame($name, (new PdoUserRepository($this->connection))->findById($name)?->id);
    }

    public function testABlankChildNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createUserManagementService()->addUser('   ');
    }

    public function testAChildThatAlreadyExistsIsRefused(): void
    {
        $service = $this->createUserManagementService();
        $service->addUser('ana');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That child already exists.');
        $service->addUser('ana');
    }

    public function testTheLetterCaseDoesNotMakeAChildNew(): void
    {
        $service = $this->createUserManagementService();
        $service->addUser('Ana');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That child already exists.');
        $service->addUser('ana');
    }

    public function testAMappingToAnUnknownActivityIsRefused(): void
    {
        $limitId = $this->createUserManagementService()->addUser('u1');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown activity.');
        $this->createMappingManagementService()->addMapping(9999, $limitId);
    }

    public function testAMappingToAnUnknownLimitIsRefused(): void
    {
        $classId = $this->createClassManagementService()->addClass('game');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown limit.');
        $this->createMappingManagementService()->addMapping($classId, 9999);
    }

    public function testAMappingThatExistsIsRefused(): void
    {
        $this->createUserManagementService()->addUser('u1');
        $limitId = $this->createLimitManagementService()->addLimit('u1', 'Games');
        $classId = $this->createClassManagementService()->addClass('game');
        $mappingService = $this->createMappingManagementService();
        $mappingService->addMapping($classId, $limitId);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That activity already counts against that limit.');
        $mappingService->addMapping($classId, $limitId);
    }

    public function testAPatternForAnUnknownActivityIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown activity.');

        $this->createClassificationManagementService()->addClassification(9999, 1, 'foo');
    }

    public function testEnsuringAMappingIsQuietWhenItExists(): void
    {
        $totalId = $this->createUserManagementService()->addUser('u1');
        $classId = $this->createClassManagementService()->addClass('game');
        $mappingService = $this->createMappingManagementService();

        $mappingService->ensureMapping($classId, $totalId);
        $mappingService->ensureMapping($classId, $totalId);

        $this->assertContains($totalId, (new PdoClassLimitMappingRepository($this->connection))->findLimitIdsByClass($classId));
    }

    public function testMappingLifecycle(): void
    {
        $limitService = $this->createLimitManagementService();
        $classService = $this->createClassManagementService();
        $mappingService = $this->createMappingManagementService();
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');

        $limitId = $limitService->addLimit('u1', 'Games');
        $classId = $classService->addClass('game');

        $mappingService->addMapping($classId, $limitId);
        $limits = (new PdoClassLimitMappingRepository($this->connection))->findLimitIdsByClass($classId);
        $this->assertContains($limitId, $limits);

        $mappingService->removeMapping($classId, $limitId);
        $limits = (new PdoClassLimitMappingRepository($this->connection))->findLimitIdsByClass($classId);
        $this->assertNotContains($limitId, $limits);
    }

    public function testTheTotalCanBeSwitchedOffForAnActivityButNotForEverythingElse(): void
    {
        $mappingService = $this->createMappingManagementService();
        $totalId = $this->createUserManagementService()->addUser('u1');
        $schoolId = $this->createClassManagementService()->addClass('school');
        $repository = new PdoClassLimitMappingRepository($this->connection);
        $this->assertContains($totalId, $repository->findLimitIdsByClass($schoolId), 'school starts out using the total');
        $this->assertContains($totalId, $repository->findLimitIdsByClass(Defaults::DEFAULT_CLASS_ID), 'unsorted use starts out using the total');
        $mappingService->removeMapping($schoolId, $totalId);
        $mappingService->removeMapping(Defaults::DEFAULT_CLASS_ID, $totalId);

        $this->assertNotContains($totalId, $repository->findLimitIdsByClass($schoolId), 'school no longer uses the total');
        $this->assertContains($totalId, $repository->findLimitIdsByClass(Defaults::DEFAULT_CLASS_ID), 'unsorted use always does');
    }

    public function testLimitConfigWithSlots(): void
    {
        $service = $this->createLimitManagementService();
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');
        $limitId = $service->addLimit('u1', 'Games');

        $service->setLimitConfig('u1', $limitId, 'times', '10:00-12:00,14:00-16:00');
        $config = (new PdoConfigRepository($this->connection))->getLimitConfig($limitId);
        $this->assertSame('10:00-12:00,14:00-16:00', $config['times']);

        $service->clearLimitConfig('u1', $limitId, 'times');
        $config = (new PdoConfigRepository($this->connection))->getLimitConfig($limitId);
        $this->assertArrayNotHasKey('times', $config);
    }

    public function testConfigManagement(): void
    {
        $service = $this->createConfigManagementService();
        $this->createUserManagementService()->addUser('u1');

        $service->setGlobalConfig('theme', 'dark');
        $service->setUserConfig('u1', 'theme', 'light');

        $configRepository = new PdoConfigRepository($this->connection);
        $this->assertSame(
            [
                'theme' => 'dark',
                'total_limit_minutes_day' => '0',
                'total_limit_name' => 'Total',
            ],
            $configRepository->getGlobalConfig()
        );
        $this->assertSame(['theme' => 'light'], $configRepository->getUserConfig('u1'));

        $service->clearUserConfig('u1', 'theme');
        $service->clearGlobalConfig('theme');
        $this->assertSame(
            [
                'total_limit_minutes_day' => '0',
                'total_limit_name' => 'Total',
            ],
            $configRepository->getGlobalConfig()
        );
        $this->assertSame([], $configRepository->getUserConfig('u1'));
    }

    public function testInvalidSlotConfigThrows(): void
    {
        $service = $this->createLimitManagementService();
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');
        $limitId = $service->addLimit('u1', 'Games');

        $this->expectException(InvalidSlotException::class);
        $service->setLimitConfig('u1', $limitId, 'times', '10:00');
    }

    public function testOverrideManagement(): void
    {
        $limitService = $this->createLimitManagementService();
        $classService = $this->createClassManagementService();
        $mappingService = $this->createMappingManagementService();
        $overrideService = $this->createOverrideManagementService();
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');

        $limitId = $limitService->addLimit('u1', 'Games');
        $classId = $classService->addClass('game');
        $mappingService->addMapping($classId, $limitId);

        $date = $this->clock->now()->format('Y-m-d');
        $further = $overrideService->setMinutes('u1', $date, $limitId, 60);
        $this->assertSame([], $further);

        $overrides = (new PdoOverrideRepository($this->connection))->findByUserForDate('u1', $date);
        $this->assertSame(60, $overrides[$limitId]['minutes']);

        $overrideService->clearOverrides('u1', $date, $limitId);
        $overrides = (new PdoOverrideRepository($this->connection))->findByUserForDate('u1', $date);
        $this->assertArrayNotHasKey($limitId, $overrides);
    }

    public function testUnlockingADayUndoesAZeroMinutesBlockButKeepsOtherOverrides(): void
    {
        $limitService = $this->createLimitManagementService();
        $overrideService = $this->createOverrideManagementService();
        $this->createUserManagementService()->addUser('u1');
        $limitId = $limitService->addLimit('u1', 'Games');
        $date = $this->clock->now()->format('Y-m-d');
        $repository = new PdoOverrideRepository($this->connection);

        $overrideService->setMinutes('u1', $date, $limitId, 0);
        $overrideService->setSlots('u1', $date, $limitId, '10:00-12:00');
        $overrideService->unlock('u1', $date, $limitId);

        $override = $repository->findByUserForDate('u1', $date)[$limitId];
        $this->assertArrayNotHasKey('minutes', $override);
        $this->assertTrue($override['unlocked']);
        $this->assertSame('10:00-12:00', $override['slots']);
    }

    public function testUnlockingADayKeepsMinutesThatGiveTime(): void
    {
        $limitService = $this->createLimitManagementService();
        $overrideService = $this->createOverrideManagementService();
        $this->createUserManagementService()->addUser('u1');
        $limitId = $limitService->addLimit('u1', 'Games');
        $date = $this->clock->now()->format('Y-m-d');

        $overrideService->setMinutes('u1', $date, $limitId, 45);
        $overrideService->unlock('u1', $date, $limitId);

        $override = (new PdoOverrideRepository($this->connection))->findByUserForDate('u1', $date)[$limitId];
        $this->assertSame(45, $override['minutes']);
        $this->assertTrue($override['unlocked']);
    }

    public function testLimitMutationsRequireTheOwningUser(): void
    {
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');
        $userService->addUser('u2');
        $limitId = $this->createLimitManagementService()->addLimit('u2', 'Games');

        $this->expectException(\Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException::class);
        $this->createLimitManagementService()->renameLimit('u1', $limitId, 'Hacked');
    }

    public function testOverrideMutationsRequireTheOwningUser(): void
    {
        $userService = $this->createUserManagementService();
        $userService->addUser('u1');
        $userService->addUser('u2');
        $limitId = $this->createLimitManagementService()->addLimit('u2', 'Games');

        $this->expectException(\Zieren\WYT\Domain\Exception\LimitNotOwnedByUserException::class);
        $this->createOverrideManagementService()->setMinutes('u1', '2024-01-01', $limitId, 60);
    }

    public function testPruningRemovesOldActivity(): void
    {
        $userService = $this->createUserManagementService();
        $limitService = $this->createLimitManagementService();
        $classService = $this->createClassManagementService();
        $mappingService = $this->createMappingManagementService();
        $userService->addUser('u1');
        $limitId = $limitService->addLimit('u1', 'Games');
        $mappingService->addMapping(Defaults::DEFAULT_CLASS_ID, $limitId);

        $classId = $classService->addClass('game');
        $this->clock->advance(1);
        $recordService = new \Zieren\WYT\Application\Service\RecordActivityService(
            $this->clock,
            new ClassificationService(
                new PdoClassificationRepository($this->connection),
                new PdoClassLimitMappingRepository($this->connection)
            ),
            new PdoActivityRepository($this->connection),
            new PdoUserRepository($this->connection),
            new PdoConfigRepository($this->connection),
            new \Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager($this->connection)
        );
        $recordService->execute('u1', '', ['title']);
        $this->assertCount(1, $this->connection->query('SELECT * FROM activity'));

        $pruneService = new PruningService(
            new PdoActivityRepository($this->connection),
            new \Psr\Log\NullLogger(),
            new \Zieren\WYT\Infrastructure\Logging\LogPruner(new \Psr\Log\NullLogger())
        );
        $pruneService->prune($this->clock->now()->modify('+1 day'));
        $this->assertCount(0, $this->connection->query('SELECT * FROM activity'));
    }

    private function createLimitManagementService(): LimitManagementService
    {
        return new LimitManagementService(
            new PdoLimitRepository($this->connection),
            new PdoConfigRepository($this->connection),
            new SlotParser($this->clock)
        );
    }

    private function createConfigManagementService(): ConfigManagementService
    {
        return new ConfigManagementService(new PdoConfigRepository($this->connection));
    }

    private function createEventDispatcher(): \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher
    {
        $dispatcher = new \Zieren\WYT\Infrastructure\Event\InMemoryEventDispatcher();
        $userRepository = new PdoUserRepository($this->connection);
        $mappingRepository = new PdoClassLimitMappingRepository($this->connection);
        $configRepository = new PdoConfigRepository($this->connection);

        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\UserCreated::class,
            new \Zieren\WYT\Application\Event\MapNewUserToAllClasses($mappingRepository)
        );
        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\UserCreated::class,
            new \Zieren\WYT\Application\Event\ApplyTotalLimitDefaultConfig($configRepository)
        );
        $dispatcher->listen(
            \Zieren\WYT\Domain\Event\ClassCreated::class,
            new \Zieren\WYT\Application\Event\MapNewClassToTotalLimits($userRepository, $mappingRepository)
        );

        return $dispatcher;
    }

    private function createClassManagementService(): ClassManagementService
    {
        return new ClassManagementService(
            new PdoClassRepository($this->connection),
            new \Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager($this->connection),
            new ActivityReclassificationService(
                new PdoActivityRepository($this->connection),
                new PdoClassificationRepository($this->connection)
            ),
            $this->createEventDispatcher()
        );
    }

    private function createClassificationManagementService(): ClassificationManagementService
    {
        return new ClassificationManagementService(
            new PdoClassificationRepository($this->connection),
            new PdoClassRepository($this->connection)
        );
    }

    private function createMappingManagementService(): MappingManagementService
    {
        return new MappingManagementService(
            new PdoClassLimitMappingRepository($this->connection),
            new PdoUserRepository($this->connection),
            new PdoClassRepository($this->connection),
            new PdoLimitRepository($this->connection)
        );
    }

    private function createOverrideManagementService(): OverrideManagementService
    {
        return new OverrideManagementService(
            new PdoOverrideRepository($this->connection),
            new PdoLimitRepository($this->connection),
            new \Zieren\WYT\Infrastructure\Persistence\PdoLimitOverlapQuery($this->connection),
            new SlotParser($this->clock)
        );
    }

    private function createUserManagementService(): UserManagementService
    {
        return new UserManagementService(
            new PdoUserRepository($this->connection),
            new PdoLimitRepository($this->connection),
            new \Zieren\WYT\Infrastructure\Persistence\PdoTransactionManager($this->connection),
            new PdoConfigRepository($this->connection),
            $this->createEventDispatcher()
        );
    }
}
