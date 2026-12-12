<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Action\GetActivityExportAction;
use Zieren\WYT\Application\Action\GetAlertsAction;
use Zieren\WYT\Application\Action\GetAlertsLiveAction;
use Zieren\WYT\Application\Action\GetChartsAction;
use Zieren\WYT\Application\Action\GetChildAction;
use Zieren\WYT\Application\Action\GetIndex;
use Zieren\WYT\Application\Action\GetPatternCheckAction;
use Zieren\WYT\Application\Action\GetPatternPreviewAction;
use Zieren\WYT\Application\Action\GetReportAction;
use Zieren\WYT\Application\Action\GetSuggestionsAction;
use Zieren\WYT\Application\Action\PostAlertsAction;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Query\ActivityExport;
use Zieren\WYT\Application\Query\ActivityExportRequest;
use Zieren\WYT\Application\Query\ActivityHistoryService;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Application\Query\DeviceListQuery;
use Zieren\WYT\Application\Query\PatternPreviewQuery;
use Zieren\WYT\Application\Query\RuleSuggestionService;
use Zieren\WYT\Application\Report\WeeklyReportQuery;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Audit\AuditLogQuery;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Infrastructure\Http\AlertBanner;

/**
 * The parent pages must reach their data and commands through the parent API, never through repositories,
 * services or the command bus. The BASELINE is the debt of today: it may only shrink (a stale entry fails),
 * and nothing new may appear. Plain token scan and reflection: no container, no database.
 *
 * Known limits of the scanner: class names inside string literals are invisible (a container->get('Zieren\...')),
 * unqualified names in AlertBanner's own namespace (Infrastructure\Http) are not checked, a `use ... as Alias` of
 * Caller hides Caller::parent(), and grouped use statements are refused rather than parsed.
 */
class ActionDependenciesTest extends TestCase
{
    private const ACTION_NAMESPACE = 'Zieren\WYT\Application\Action';
    private const API_READ = 'Zieren\WYT\Application\Api\Read\\';

    /** Prefix of a forbidden dependency => rule name. A page Action next to the page is covered by siblingRule(). */
    private const FORBIDDEN = [
        'Zieren\WYT\Domain\Repository\\' => 'repository',
        'Zieren\WYT\Application\Query\\' => 'query service',
        'Zieren\WYT\Application\Report\\' => 'report query',
        'Zieren\WYT\Application\Service\\' => 'application service',
        'Zieren\WYT\Application\Command\CommandBus' => 'command bus',
        'Zieren\WYT\Application\Command\FormCommandFactory' => 'form command factory',
        'Zieren\WYT\Infrastructure\Persistence\\' => 'persistence',
        'Zieren\WYT\Domain\Audit\\' => 'audit',
        self::API_READ => 'api reader (pages go through ParentApi)',
    ];

    /** The parent pages: web Actions that must end up on the shared path. */
    private const PAGES = [
        'GetIndex', 'GetChildAction', 'GetAlertsAction', 'GetAlertsLiveAction', 'GetChartsAction', 'GetActivityExportAction',
        'GetSuggestionsAction', 'GetReportAction', 'GetPatternPreviewAction', 'GetPatternCheckAction', 'PostIndex', 'PostAlertsAction',
    ];

    /** Action files that are not parent pages (no ParentApi equivalent), each with its reason. */
    private const EXEMPT = [
        'GetLoginAction' => 'login: session handling',
        'PostLoginAction' => 'login: session handling and throttle',
        'GetSetupAction' => 'first-run setup, before any parent exists',
        'PostSetupAction' => 'first-run setup, before any parent exists',
        'PostLogoutAction' => 'session handling',
        'PostDeviceAction' => 'one-time enrollment token rendered once',
        'PostDeviceUninstallCodeAction' => 'one-time uninstall code rendered once',
        'GetTokensAction' => 'parent tokens: management of the API credentials itself',
        'PostTokensAction' => 'parent tokens: one-time secret rendered once',
        'GetClientDownloadAction' => 'streams the client installer',
        'PostRxAction' => 'device protocol',
        'GetConfigAction' => 'device protocol',
        'GetMetricsAction' => 'operations endpoint',
        'GetReadinessAction' => 'operations endpoint',
    ];

    /** Class => the forbidden dependencies it still has today. Remove an entry in the commit that removes the dependency. */
    private const BASELINE = [
        GetIndex::class => [DeviceListQuery::class, AdminViewService::class, ClientConfigService::class, ClientPackageService::class, RetentionServiceInterface::class, AuditLogQuery::class],
        GetChildAction::class => [GetIndex::class, ActivityHistoryService::class, DeviceListQuery::class],
        GetAlertsAction::class => [AlertEvaluator::class, AlertRepositoryInterface::class],
        GetAlertsLiveAction::class => [AlertRepositoryInterface::class],
        GetChartsAction::class => [ActivityTrendService::class, UserRepositoryInterface::class],
        GetActivityExportAction::class => [ActivityExport::class, ActivityExportRequest::class, ActivityTrendService::class],
        GetSuggestionsAction::class => [RuleSuggestionService::class, UserRepositoryInterface::class],
        GetReportAction::class => [WeeklyReportQuery::class],
        GetPatternPreviewAction::class => [PatternPreviewQuery::class],
        GetPatternCheckAction::class => [PatternPreviewQuery::class],
        AlertBanner::class => [AlertRepositoryInterface::class],
    ];

    /** The only files that may build a session-parent caller (the web POSTs, which skip the level checks on purpose). */
    private const PARENT_CALLER_FILES = ['Application/Action/PostIndex.php', 'Application/Action/PostAlertsAction.php'];

    public function testNoDependencyOutsideTheBaseline(): void
    {
        $problems = [];
        foreach (self::subjects() as $class => $file) {
            foreach (array_diff(self::forbiddenDependencies($class, $file), self::BASELINE[$class] ?? []) as $dependency) {
                $problems[] = "$class depends on $dependency (" . self::ruleOf($dependency) . '): read it through ParentApi, or add it to BASELINE only if it is not new.';
            }
        }
        $this->assertSame([], $problems);
    }

    public function testBaselineHasNoStaleEntry(): void
    {
        $subjects = self::subjects();
        $problems = [];
        foreach (self::BASELINE as $class => $dependencies) {
            if (!isset($subjects[$class])) {
                $problems[] = "$class is not a scanned class any more: remove it from BASELINE.";
                continue;
            }
            foreach (array_diff($dependencies, self::forbiddenDependencies($class, $subjects[$class])) as $dependency) {
                $problems[] = "$class no longer depends on $dependency: remove $dependency from BASELINE.";
            }
        }
        $this->assertSame([], $problems);
    }

    public function testEveryActionFileIsInScopeOrExempt(): void
    {
        $files = array_map(static fn(string $file): string => basename($file, '.php'), self::actionFiles());
        $this->assertSame([], array_values(array_intersect(self::PAGES, array_keys(self::EXEMPT))), 'a file is both a page and exempt');
        $classified = array_merge(self::PAGES, array_keys(self::EXEMPT));
        $this->assertSame([], array_values(array_diff($files, $classified)), 'new Action file: add it to PAGES, or to EXEMPT with a reason.');
        $this->assertSame([], array_values(array_diff($classified, $files)), 'PAGES or EXEMPT names a file that does not exist: remove it.');
        foreach (self::EXEMPT as $name => $reason) {
            $this->assertNotSame('', trim($reason), "$name is exempt without a reason");
        }
    }

    public function testSessionParentCallerIsBuiltOnlyInTheWebPosts(): void
    {
        $offenders = [];
        foreach (self::sourceFiles() as $relative => $file) {
            if (self::callsSessionParent((string) file_get_contents($file)) && !in_array($relative, self::PARENT_CALLER_FILES, true)) {
                $offenders[] = $relative;
            }
        }
        $this->assertSame([], $offenders, 'Caller::parent() skips the level checks: only ' . implode(', ', self::PARENT_CALLER_FILES) . ' may call it.');
    }

    public function testApiReadersAreUsedOnlyInsideTheApiNamespace(): void
    {
        $offenders = [];
        foreach (self::sourceFiles() as $relative => $file) {
            if (str_starts_with($relative, 'Application/Api/')) {
                continue;
            }
            foreach (self::apiReadNamesIn((string) file_get_contents($file)) as $name) {
                $offenders[] = "$relative uses $name";
            }
        }
        $this->assertSame([], $offenders, 'Api\Read is the API\'s own layer; other code goes through ParentApi.');
    }

    public function testScannerFlagsAForbiddenUseAndAnInlineName(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Fixture;
            use Psr\Http\Message\ResponseInterface;
            use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
            class Page
            {
                public function run(): void
                {
                    $x = new \Zieren\WYT\Application\Service\AlertEvaluator();
                    // \Zieren\WYT\Application\Query\InAComment is not a dependency
                }
            }
            PHP;
        $names = self::namesIn($source);
        $this->assertSame(
            ['Zieren\WYT\Domain\Repository\UserRepositoryInterface', 'Zieren\WYT\Application\Service\AlertEvaluator'],
            array_values(array_filter($names, static fn(string $name): bool => self::ruleOf($name) !== null)),
        );
        $this->assertNull(self::ruleOf('Psr\Http\Message\ResponseInterface'));
    }

    public function testScannerFlagsAConstructorTypeInTheSameNamespace(): void
    {
        $fixture = new class (null) {
            public function __construct(public readonly ?GetIndex $index)
            {
            }
        };
        $this->assertSame([GetIndex::class], self::constructorTypes(new \ReflectionObject($fixture)));
        $this->assertSame('page action', self::ruleOf(GetIndex::class));
        $this->assertNull(self::ruleOf(self::ACTION_NAMESPACE . '\Api\JsonResponse'));
    }

    public function testScannerFlagsAnotherActionNamedInCode(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Zieren\WYT\Application\Action;
            class Fixture
            {
                public function run(GetReportAction $report): void
                {
                    $a = new GetIndex();
                    PostIndex::handle();
                    // GetChartsAction is only a comment
                    $b = 'GetAlertsAction is only a string';
                }
            }
            PHP;
        $this->assertSame(
            [self::ACTION_NAMESPACE . '\GetReportAction', self::ACTION_NAMESPACE . '\GetIndex', self::ACTION_NAMESPACE . '\PostIndex'],
            self::actionNamesIn($source, ['GetIndex', 'PostIndex', 'GetReportAction', 'GetChartsAction', 'GetAlertsAction']),
        );
    }

    public function testSessionParentCallIsFoundByTokens(): void
    {
        $this->assertTrue(self::callsSessionParent('<?php $x = Caller::parent();'));
        $this->assertTrue(self::callsSessionParent("<?php \$x = Caller\n  ::  /* why */ parent  (  );"));
        $this->assertTrue(self::callsSessionParent('<?php $x = \Zieren\WYT\Application\Api\Caller::parent();'));
        $this->assertFalse(self::callsSessionParent('<?php // Caller::parent( is only a comment'));
        $this->assertFalse(self::callsSessionParent("<?php /** Caller::parent() */ \$x = Caller::admin(); parent::__construct();"));
    }

    public function testApiReadNamesAreFoundInCodeOnly(): void
    {
        $source = <<<'PHP'
            <?php
            use Zieren\WYT\Application\Api\Read\DeviceReader;
            use Zieren\WYT\Application\Api\ParentApi;
            // \Zieren\WYT\Application\Api\Read\InAComment
            $x = new \Zieren\WYT\Application\Api\Read\ChildReader();
            PHP;
        $this->assertSame(
            ['Zieren\WYT\Application\Api\Read\DeviceReader', 'Zieren\WYT\Application\Api\Read\ChildReader'],
            self::apiReadNamesIn($source),
        );
        $this->assertSame([], self::apiReadNamesIn('<?php use Zieren\WYT\Application\Api\ParentApi;'));
    }

    /** @return array<class-string, string> class => file, for the page Actions in scope plus the Twig global that reads alerts */
    private static function subjects(): array
    {
        $subjects = [];
        foreach (self::PAGES as $short) {
            $subjects[self::ACTION_NAMESPACE . '\\' . $short] = self::sourceRoot() . '/Application/Action/' . $short . '.php';
        }
        $subjects[AlertBanner::class] = self::sourceRoot() . '/Infrastructure/Http/AlertBanner.php';
        return $subjects;
    }

    /** @return list<string> */
    private static function actionFiles(): array
    {
        $files = glob(self::sourceRoot() . '/Application/Action/*.php');
        self::assertNotFalse($files);
        sort($files);
        return $files;
    }

    /** @return array<string, string> path relative to src => absolute path */
    private static function sourceFiles(): array
    {
        $root = self::sourceRoot();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
            }
        }
        ksort($files);
        return $files;
    }

    private static function sourceRoot(): string
    {
        return dirname(__DIR__, 2) . '/src';
    }

    /** @return list<string> the forbidden dependencies of one class, sorted */
    private static function forbiddenDependencies(string $class, string $file): array
    {
        $source = (string) file_get_contents($file);
        $dependencies = array_merge(self::namesIn($source), self::constructorTypes(new \ReflectionClass($class)));
        if (str_starts_with($class, self::ACTION_NAMESPACE . '\\')) {
            $shortNames = array_map(static fn(string $path): string => basename($path, '.php'), self::actionFiles());
            $dependencies = array_merge($dependencies, self::actionNamesIn($source, $shortNames));
        }
        $forbidden = array_filter(array_unique($dependencies), static fn(string $name): bool => $name !== $class && self::ruleOf($name) !== null);
        sort($forbidden);
        return $forbidden;
    }

    /** @return list<string> every qualified name in code (use statements and inline names), without the leading backslash; comments are not code */
    private static function namesIn(string $source): array
    {
        $tokens = token_get_all($source);
        $names = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NS_SEPARATOR && ($tokens[$i + 1] ?? null) === '{') {
                throw new \LogicException('grouped use statements are not supported by this scanner: write one use per class');
            }
            if ($token[0] === T_NAME_QUALIFIED || $token[0] === T_NAME_FULLY_QUALIFIED) {
                $names[] = ltrim($token[1], '\\');
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $shortNames the Action class names (file basenames)
     * @return list<string> the qualified names of the Actions that code names unqualified (new, static call, parameter type): a same-namespace class needs no use
     */
    private static function actionNamesIn(string $source, array $shortNames): array
    {
        $names = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_STRING && in_array($token[1], $shortNames, true)) {
                $names[] = self::ACTION_NAMESPACE . '\\' . $token[1];
            }
        }
        return array_values(array_unique($names));
    }

    /** @return bool whether the code calls Caller::parent(), whatever the whitespace or comments between the tokens */
    private static function callsSessionParent(string $source): bool
    {
        $code = array_values(array_filter(
            token_get_all($source),
            static fn(mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        foreach ($code as $i => $token) {
            $isCaller = is_array($token)
                && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && ($token[1] === 'Caller' || str_ends_with($token[1], '\Caller'));
            $next = $code[$i + 1] ?? null;
            $method = $code[$i + 2] ?? null;
            if ($isCaller && is_array($next) && $next[0] === T_DOUBLE_COLON
                && is_array($method) && $method[0] === T_STRING && strtolower($method[1]) === 'parent'
                && ($code[$i + 3] ?? null) === '(') {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> the Api\Read names that code uses (use statements and inline names) */
    private static function apiReadNamesIn(string $source): array
    {
        return array_values(array_filter(self::namesIn($source), static fn(string $name): bool => str_starts_with($name, self::API_READ)));
    }

    /** @return list<string> the class names in the constructor parameter types, which a same-namespace class needs no use for */
    private static function constructorTypes(\ReflectionClass $class): array
    {
        $names = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            foreach ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$type] as $member) {
                if ($member instanceof \ReflectionNamedType && !$member->isBuiltin()) {
                    $names[] = $member->getName();
                }
            }
        }
        return $names;
    }

    private static function ruleOf(string $dependency): ?string
    {
        foreach (self::FORBIDDEN as $prefix => $rule) {
            if (str_starts_with($dependency, $prefix)) {
                return $rule;
            }
        }
        $inActionNamespace = str_starts_with($dependency, self::ACTION_NAMESPACE . '\\');
        return $inActionNamespace && !str_contains(substr($dependency, strlen(self::ACTION_NAMESPACE) + 1), '\\') ? 'page action' : null;
    }
}
