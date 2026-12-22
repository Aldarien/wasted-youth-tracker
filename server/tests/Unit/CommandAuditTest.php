<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Zieren\WYT\Application\Audit\AuditingCommandBus;
use Zieren\WYT\Application\Audit\CommandAuditFormatter;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Application\Command\AddAccessRuleCommand;
use Zieren\WYT\Application\Command\AddUserCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Command\CreateFirstParentCommand;
use Zieren\WYT\Application\Command\LoginCommand;
use Zieren\WYT\Application\Command\SetGlobalConfigCommand;
use Zieren\WYT\Application\Command\SetOverrideMinutesCommand;
use Zieren\WYT\Application\Command\SetOverrideSlotsCommand;
use Zieren\WYT\Application\Command\GrantMinutesCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SlotExpression;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Entity\ParentToken;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\ArrayParentSession;

final class CommandAuditTest extends TestCase
{
    /** @var list<array{?int, string, string, string, int, ?int}> */
    private array $recorded = [];
    private ArrayParentSession $session;
    private TokenIdentity $identity;
    private AuditingCommandBus $bus;
    private CommandBus $inner;

    protected function setUp(): void
    {
        $this->recorded = [];
        $this->session = new ArrayParentSession();
        $this->identity = new TokenIdentity();
        $this->inner = new CommandBus();
        $recorded = &$this->recorded;
        $logger = new class ($recorded) implements AuditLogger {
            /** @param list<array{?int, string, string, string, int, ?int}> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function record(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void
            {
                $this->rows[] = [$parentId, $action, $subject, $detail, $at, $tokenId];
            }
        };
        $this->bus = new AuditingCommandBus(
            $this->inner,
            $logger,
            new CommandAuditFormatter(),
            $this->session,
            new FrozenClock(new DateTimeImmutable('@5000')),
            new NullLogger(),
            $this->identity
        );
        foreach ([
            AddUserCommand::class, GrantMinutesCommand::class, UnlockOverrideCommand::class, SetOverrideMinutesCommand::class,
            SetOverrideSlotsCommand::class, SetGlobalConfigCommand::class, CreateFirstParentCommand::class,
            LoginCommand::class,
        ] as $class) {
            $this->bus->register($class, static function (Command $command): void {
            });
        }
    }

    public function testRecordsActionSubjectParentAndTime(): void
    {
        $this->session->login(7);

        $this->bus->dispatch(new AddUserCommand('kid'));

        $this->assertSame([[7, 'AddUserCommand', 'kid', '{"userId":"kid"}', 5000, null]], $this->recorded);
    }

    public function testATokensActionsAreRecordedForItsParentAndTheToken(): void
    {
        $this->identity->set(new ParentToken(3, 7, 'laptop', TokenLevel::Daily, 'h', 1, 9000));

        $this->bus->dispatch(new AddUserCommand('kid'));

        $this->assertSame([7, 'AddUserCommand', 'kid', '{"userId":"kid"}', 5000, 3], $this->recorded[0]);
    }

    public function testParentIdIsNullWithoutASignedInParent(): void
    {
        $this->bus->dispatch(new AddUserCommand('kid'));

        $this->assertNull($this->recorded[0][0]);
    }

    public function testUnlockAndOverridesAreRecordedExplicitly(): void
    {
        $this->bus->dispatch(new UnlockOverrideCommand('kid', '2026-01-02', 3));
        $this->bus->dispatch(new SetOverrideMinutesCommand('kid', '2026-01-02', 3, new Minutes(45)));
        $this->bus->dispatch(new SetOverrideSlotsCommand('kid', '2026-01-02', 3, new SlotExpression('16:00-17:00')));

        $this->assertSame('UnlockOverrideCommand', $this->recorded[0][1]);
        $this->assertSame('kid / limit 3 / 2026-01-02', $this->recorded[0][2]);
        $this->assertSame('SetOverrideMinutesCommand', $this->recorded[1][1]);
        $this->assertStringContainsString('"minutes":45', $this->recorded[1][3]);
        $this->assertStringContainsString('"slots":"16:00-17:00"', $this->recorded[2][3]);
    }

    public function testGrantedMinutesNameTheChildTheLimitAndTheMinutes(): void
    {
        $this->bus->dispatch(new GrantMinutesCommand('kid', 3, 20));

        $this->assertSame('GrantMinutesCommand', $this->recorded[0][1]);
        $this->assertSame('kid / limit 3 / 20 minutes', $this->recorded[0][2]);
        $this->assertStringContainsString('"minutes":20', $this->recorded[0][3]);
    }

    public function testAnAddedBlockOrAllowEntrySaysWhatItIs(): void
    {
        $formatter = new CommandAuditFormatter();

        $block = $formatter->describe(new AddAccessRuleCommand('kid', new AccessRule('site', 'block', 'YouTube.com')));
        $this->assertSame('kid', $block['subject']);
        $this->assertSame(
            '{"userId":"kid","rule":{"mode":"block","kind":"site","pattern":"youtube.com"}}',
            $block['detail']
        );

        $except = $formatter->describe(new AddAccessRuleCommand('kid', new AccessRule('app', 'except', 'spotify', 5000)));
        $this->assertSame(
            ['mode' => 'except', 'kind' => 'app', 'pattern' => 'spotify.exe', 'until' => date('c', 5000)],
            json_decode($except['detail'], true)['rule']
        );
    }

    public function testAnEntryForEveryoneIsNamedByItsPattern(): void
    {
        $described = (new CommandAuditFormatter())
            ->describe(new AddAccessRuleCommand(null, new AccessRule('app', 'allow', 'calc.exe')));

        $this->assertSame('calc.exe', $described['subject']);
    }

    public function testPasswordsAreNeverRecorded(): void
    {
        $this->bus->dispatch(new CreateFirstParentCommand('mum', 'hunter2-secret-pass'));

        $row = $this->recorded[0];
        $this->assertSame('mum', $row[2]);
        $this->assertStringNotContainsString('hunter2-secret-pass', $row[3]);
        $this->assertStringContainsString(CommandAuditFormatter::REDACTED, $row[3]);
    }

    public function testSecretConfigValuesAreRedactedByKey(): void
    {
        foreach (['api_token', 'signing_secret', 'private_key', 'smtp_password'] as $key) {
            $this->bus->dispatch(new SetGlobalConfigCommand($key, 'TOPSECRETVALUE'));
        }
        $this->bus->dispatch(new SetGlobalConfigCommand('theme', 'dark'));

        foreach (array_slice($this->recorded, 0, 4) as $row) {
            $this->assertStringNotContainsString('TOPSECRETVALUE', $row[3]);
        }
        $this->assertStringContainsString('"value":"dark"', $this->recorded[4][3]);
    }

    public function testRedactionListCoversTheKnownSecretNames(): void
    {
        $formatter = new CommandAuditFormatter();
        $probe = new class ('x', 'p1', 'p2', 't', 's', 'k') implements Command {
            public function __construct(
                public readonly string $userId,
                public readonly string $password,
                public readonly string $passwordConfirm,
                public readonly string $token,
                public readonly string $secret,
                public readonly string $privateKey
            ) {
            }
        };

        $detail = $formatter->describe($probe)['detail'];

        foreach (['p1', 'p2', '"t"', '"s"', '"k"'] as $leak) {
            $this->assertStringNotContainsString($leak, $detail);
        }
        $this->assertStringContainsString('"userId":"x"', $detail);
    }

    public function testSensitiveParameterAttributeRedactsAnyName(): void
    {
        $probe = new class ('visible', 'hidden-value') implements Command {
            public function __construct(
                public readonly string $label,
                #[\SensitiveParameter]
                public readonly string $note
            ) {
            }
        };

        $detail = (new CommandAuditFormatter())->describe($probe)['detail'];

        $this->assertStringNotContainsString('hidden-value', $detail);
        $this->assertStringContainsString('visible', $detail);
    }

    public function testLoginIsNotAudited(): void
    {
        $this->bus->dispatch(new LoginCommand('mum', 'pw'));

        $this->assertSame([], $this->recorded);
    }

    public function testFailedCommandsAreNotRecorded(): void
    {
        $this->bus->register(AddUserCommand::class, static function (Command $command): void {
            throw new \InvalidArgumentException('nope');
        });

        try {
            $this->bus->dispatch(new AddUserCommand('kid'));
            $this->fail('expected exception');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame([], $this->recorded);
    }

    public function testAuditFailureDoesNotBreakTheCommand(): void
    {
        $bus = new AuditingCommandBus(
            $this->inner,
            new class implements AuditLogger {
                public function record(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void
                {
                    throw new \RuntimeException('db down');
                }
            },
            new CommandAuditFormatter(),
            $this->session,
            new FrozenClock(new DateTimeImmutable('@1')),
            new NullLogger(),
            new TokenIdentity()
        );
        $handled = false;
        $bus->register(AddUserCommand::class, static function (Command $command) use (&$handled): void {
            $handled = true;
        });

        $bus->dispatch(new AddUserCommand('kid'));

        $this->assertTrue($handled);
    }
}
