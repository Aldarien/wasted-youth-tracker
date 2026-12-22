<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\Binary\FloorDivBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\Node;
use Twig\Source;
use Twig\TwigFunction;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Infrastructure\I18n\Preferences;
use Zieren\WYT\Infrastructure\I18n\TwigPreferencesExtension;

/**
 * Every literal t('…') of the templates and the PHP code has a translation with the same
 * {placeholders}. A text added without one fails here instead of showing up in English.
 */
final class TranslationCatalogTest extends TestCase
{
    /** Texts that reach t() through a variable, so the scan cannot see them. */
    private const THROUGH_VARIABLES = [
        // Day and month names of a date (child.twig)
        'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
        'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September',
        'October', 'November', 'December',
        // View models and queries
        'less than 1 min', 'never', '(unnamed)', '(unknown device)',
        // First-time setup errors (setup.twig)
        'The two passwords do not match.',
        'Username must be 3 to 64 characters: letters, digits, dot, dash or underscore.',
        'Password must be between 12 and 256 characters.',
        // A refusal sent by a middleware (PreferencesMiddleware)
        'Invalid or missing CSRF token. Reload the page and try again.',
        // Refusals of the access token form (translated by PreferencesMiddleware)
        'Give the token a name.', 'Use a shorter name.', 'Choose 30, 90 or 365 days.', 'Choose a level.',
    ];

    /** @return array<string, string> */
    private static function catalog(): array
    {
        return (new Preferences())->catalog('es');
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/\{[a-z]+\}/', $text, $matches);
        $names = array_values(array_unique($matches[0]));
        sort($names);
        return $names;
    }

    /** @return array<string, Node> template name => syntax tree */
    private static function templates(): array
    {
        $directory = dirname(__DIR__, 2) . '/resources/views';
        $twig = new Environment(new FilesystemLoader($directory));
        $twig->addExtension(new TwigPreferencesExtension(new Preferences()));
        $twig->addFunction(new TwigFunction('csrf_field', static fn (): string => ''));
        $trees = [];
        foreach (glob($directory . '/*.twig') ?: [] as $file) {
            $source = new Source((string) file_get_contents($file), basename($file));
            $trees[basename($file)] = $twig->parse($twig->tokenize($source));
        }
        return $trees;
    }

    /** @return iterable<Node> */
    private static function walk(Node $node): iterable
    {
        yield $node;
        foreach ($node as $child) {
            yield from self::walk($child);
        }
    }

    private static function isTranslation(Node $node): bool
    {
        return $node instanceof FunctionExpression && $node->getAttribute('name') === 't';
    }

    /**
     * The literal texts a first argument can be: itself, or both sides of a `a ? 'x' : 'y'`.
     *
     * @return list<string>
     */
    private static function literals(Node $node): array
    {
        if ($node instanceof ConstantExpression) {
            return [(string) $node->getAttribute('value')];
        }
        if ($node instanceof ConditionalTernary) {
            return array_merge(self::literals($node->getNode('left')), self::literals($node->getNode('right')));
        }
        return [];
    }

    /** @return array<string, AbstractExpression> the {name: value} argument of a t() call */
    private static function parameters(Node $call): array
    {
        $arguments = $call->getNode('arguments');
        if (!$arguments->hasNode('1')) {
            return [];
        }
        $hash = $arguments->getNode('1');
        self::assertInstanceOf(ArrayExpression::class, $hash);
        $parameters = [];
        foreach ($hash->getKeyValuePairs() as $pair) {
            $parameters[(string) $pair['key']->getAttribute('value')] = $pair['value'];
        }
        return $parameters;
    }

    public function testEveryTextOfTheTemplatesIsTranslated(): void
    {
        $catalog = self::catalog();
        $missing = [];
        $count = 0;
        foreach (self::templates() as $name => $tree) {
            foreach (self::walk($tree) as $node) {
                if (!self::isTranslation($node)) {
                    continue;
                }
                $given = array_keys(self::parameters($node));
                $used = [];
                foreach (self::literals($node->getNode('arguments')->getNode('0')) as $key) {
                    $count++;
                    if (!isset($catalog[$key])) {
                        $missing[] = "$name: $key";
                    }
                    foreach (self::placeholders($key) as $placeholder) {
                        $used[] = trim($placeholder, '{}');
                        $this->assertContains(trim($placeholder, '{}'), $given, "$name: no value for $placeholder in: $key");
                    }
                }
                if ($used !== []) {
                    $this->assertSame([], array_values(array_diff($given, $used)), "$name: unused parameter");
                }
            }
        }
        $this->assertGreaterThan(300, $count, 'the scan found the texts');
        $this->assertSame([], $missing, "not in lang/es.php:\n" . implode("\n", $missing));
    }

    /** A t(…)|raw prints HTML, so whatever it is given must already be escaped (or be a number). */
    public function testUnescapedTextsOnlyTakeEscapedParameters(): void
    {
        $checked = 0;
        foreach (self::templates() as $name => $tree) {
            foreach (self::walk($tree) as $node) {
                if (!$node instanceof FilterExpression || $node->getAttribute('name') !== 'raw'
                    || !self::isTranslation($node->getNode('node'))) {
                    continue;
                }
                foreach (self::parameters($node->getNode('node')) as $parameter => $value) {
                    $checked++;
                    $safe = $value instanceof ConstantExpression || $value instanceof FloorDivBinary
                        || ($value instanceof FilterExpression && in_array($value->getAttribute('name'), ['e', 'escape', 'length'], true));
                    $this->assertTrue($safe, "$name: {{$parameter}} of an unescaped text needs |e");
                }
            }
        }
        $this->assertGreaterThan(20, $checked, 'the scan found the unescaped texts');
    }

    public function testEveryTextOfThePhpCodeIsTranslated(): void
    {
        $catalog = self::catalog();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        $count = 0;
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all('/->t\(\s*\'((?:\\\\.|[^\'\\\\])*)\'/', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $literal) {
                $key = str_replace(["\\'", '\\\\'], ["'", '\\'], $literal);
                $count++;
                $this->assertArrayHasKey($key, $catalog, $file->getFilename());
            }
        }
        $this->assertGreaterThan(10, $count, 'the scan found the texts');
    }

    public function testTextsPassedThroughVariablesAreTranslated(): void
    {
        $catalog = self::catalog();
        $keys = array_merge(self::THROUGH_VARIABLES, array_map(static fn (AlertType $t): string => $t->label(), AlertType::cases()));
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $catalog);
        }
    }

    public function testTranslationsKeepThePlaceholders(): void
    {
        foreach (self::catalog() as $english => $spanish) {
            $this->assertSame(self::placeholders($english), self::placeholders($spanish), $english);
            $this->assertNotSame('', $spanish, $english);
        }
    }

    public function testNoTextIsTranslatedTwice(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/I18n/lang/es.php');
        preg_match_all('/^    \'((?:\\\\.|[^\'\\\\])*)\'(?:\s*)(?:=>|$)/m', $source, $matches);
        $repeated = array_keys(array_filter(array_count_values($matches[1]), static fn (int $n): bool => $n > 1));
        $this->assertSame([], $repeated);
    }
}
