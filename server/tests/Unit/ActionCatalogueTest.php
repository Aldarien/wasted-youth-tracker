<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Api\Action\ActionDefinition;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\Field;
use Zieren\WYT\Application\Api\Action\FieldType;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ActionCatalogueTest extends TestCase
{
    public function testEveryActionDeclaresALevelOrNever(): void
    {
        $catalogue = new ActionCatalogue();

        $this->assertNotSame([], $catalogue->all());
        foreach ($catalogue->all() as $name => $definition) {
            $this->assertSame($name, $definition->name);
            $this->assertTrue($definition->level === null || $definition->level instanceof TokenLevel, $name);
            $this->assertNotSame(TokenLevel::Read, $definition->level, "$name: a Read token runs nothing");
        }
        $constructor = new \ReflectionMethod(ActionDefinition::class, '__construct');
        $this->assertFalse($constructor->getParameters()[1]->isOptional(), 'the level has no default');
    }

    public function testTheFirstActionsAreInTheCatalogue(): void
    {
        $catalogue = new ActionCatalogue();

        foreach (['dismissClientError', 'acknowledgeAlert', 'acknowledgeAllAlerts', 'approveTimeRequest'] as $name) {
            $this->assertSame(TokenLevel::Daily, $catalogue->find($name)?->level, $name);
        }
        $this->assertNull($catalogue->find('noSuchAction'));
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function intInputs(): array
    {
        return [
            'int' => [7, true],
            'numeric string' => ['7', true],
            'negative string' => ['-5', true],
            'float' => [7.0, false],
            'bool' => [true, false],
            'array' => [[], false],
            'null' => [null, false],
            'empty string' => ['', false],
            'text' => ['seven', false],
            'decimal string' => ['7.5', false],
        ];
    }

    #[DataProvider('intInputs')]
    public function testIntFieldsAcceptIntsAndNumericStringsOnly(mixed $value, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Missing or invalid field: alertId');
        }

        $parsed = (new Field('alertId', FieldType::Int))->parse(['alertId' => $value]);

        $this->assertSame((int) $value, $parsed);
    }

    public function testAnOptionalIntMayBeLeftOut(): void
    {
        $field = new Field('limitId', FieldType::OptionalInt);

        $this->assertNull($field->parse([]));
        $this->assertNull($field->parse(['limitId' => '']));
        $this->assertSame(4, $field->parse(['limitId' => '4']));
        $this->expectException(\InvalidArgumentException::class);
        $field->parse(['limitId' => 4.5]);
    }

    public function testStringFieldsAreTrimmedAndMustBeStrings(): void
    {
        $field = new Field('userId', FieldType::String);

        $this->assertSame('kevin', $field->parse(['userId' => '  kevin ']));
        foreach ([7, ['kevin'], null, true, '', '   '] as $bad) {
            try {
                $field->parse(['userId' => $bad]);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Missing or invalid field: userId', $e->getMessage());
            }
        }
    }

    public function testDateFieldReadsARealCalendarDate(): void
    {
        $date = (new Field('day', FieldType::Date))->parse(['day' => ' 2026-02-28 ']);

        $this->assertSame('2026-02-28 00:00:00', $date->format('Y-m-d H:i:s'));
    }

    #[DataProvider('impossibleDates')]
    public function testDateFieldRejectsImpossibleDates(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid field: day');

        (new Field('day', FieldType::Date))->parse(['day' => $value]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function impossibleDates(): array
    {
        return [
            'february 31st' => ['2026-02-31'],
            'month 13' => ['2026-13-01'],
            'not a date' => ['tomorrow'],
            'wrong order' => ['31-01-2026'],
            'unpadded' => ['2026-2-3'],
            'int' => [20260203],
            'null' => [null],
        ];
    }

    public function testBoolFieldsAreFalseWhenLeftOutAndRejectOtherTypes(): void
    {
        $field = new Field('limitReached', FieldType::Bool);

        $this->assertFalse($field->parse([]));
        $this->assertTrue($field->parse(['limitReached' => true]));
        foreach (['true', 1, 'on', []] as $bad) {
            try {
                $field->parse(['limitReached' => $bad]);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnknownFieldsAreIgnored(): void
    {
        $definition = (new ActionCatalogue())->find('approveTimeRequest');
        $this->assertNotNull($definition);

        $parsed = $definition->parse(['alertId' => '3', 'minutes' => 15, 'userId' => 'x', 'surprise' => ['a']]);

        $this->assertSame(['alertId' => 3, 'minutes' => 15], $parsed);
    }

    public function testFieldsAreListedWithTheirTypeAndWhetherTheyAreRequired(): void
    {
        $definition = new ActionDefinition(
            'probe',
            TokenLevel::Manage,
            [new Field('a', FieldType::String), new Field('b', FieldType::OptionalInt), new Field('c', FieldType::Bool)],
            static fn (array $in) => new AcknowledgeAlertCommand(null)
        );

        $this->assertSame(
            [
                'name' => 'probe',
                'level' => 'manage',
                'fields' => [
                    ['name' => 'a', 'type' => 'string', 'required' => true],
                    ['name' => 'b', 'type' => 'int', 'required' => false],
                    ['name' => 'c', 'type' => 'bool', 'required' => false],
                ],
            ],
            $definition->describe()
        );
    }

    public function testCallerLevels(): void
    {
        $now = new DateTimeImmutable('2026-12-12 12:00');
        $build = static fn (array $in) => new AcknowledgeAlertCommand(null);
        $never = new ActionDefinition('never', null, [], $build);
        $daily = new ActionDefinition('daily', TokenLevel::Daily, [], $build);
        $manage = new ActionDefinition('manage', TokenLevel::Manage, [], $build);

        $this->assertTrue(Caller::parent()->mayRun($never, [], $now));
        $this->assertTrue(Caller::parent()->mayRun($manage, [], $now));
        $this->assertFalse(Caller::token(TokenLevel::Manage)->mayRun($never, [], $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($daily, [], $now));
        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($daily, [], $now));
        $this->assertFalse(Caller::token(TokenLevel::Daily)->mayRun($manage, [], $now));
        foreach ([$never, $daily, $manage] as $definition) {
            $this->assertFalse(Caller::token(TokenLevel::Read)->mayRun($definition, [], $now), $definition->name);
        }
        foreach ((new ActionCatalogue())->all() as $definition) {
            $this->assertFalse(Caller::token(TokenLevel::Read)->mayRun($definition, [], $now), $definition->name);
        }
    }

    public function testTheLevelMayDependOnTheInput(): void
    {
        $now = new DateTimeImmutable('2026-12-12 12:00');
        $definition = new ActionDefinition(
            'byDay',
            TokenLevel::Daily,
            [new Field('day', FieldType::Date)],
            static fn (array $in) => new AcknowledgeAlertCommand(null),
            static fn (array $in, DateTimeImmutable $now) => $in['day'] == $now->setTime(0, 0) ? TokenLevel::Daily : TokenLevel::Manage
        );
        $today = $definition->parse(['day' => '2026-12-12']);
        $other = $definition->parse(['day' => '2026-12-11']);

        $this->assertTrue($definition->levelDependsOnInput());
        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($definition, $today, $now));
        $this->assertFalse(Caller::token(TokenLevel::Daily)->mayRun($definition, $other, $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($definition, $other, $now));
    }
}
