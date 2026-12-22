<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;

/** docs/api/parent-v1.md lists every action of the catalogue with its level and fields. */
final class ParentApiDocsTest extends TestCase
{
    /** @return list<string> the lines of the document */
    private static function document(): array
    {
        // server/ is mounted at /app in the gate with docs at /docs; locally docs is a sibling.
        foreach ([dirname(__DIR__, 3) . '/docs', dirname(__DIR__, 2) . '/docs'] as $docs) {
            if (is_file($docs . '/api/parent-v1.md')) {
                return file($docs . '/api/parent-v1.md', FILE_IGNORE_NEW_LINES) ?: [];
            }
        }
        self::fail('docs/api/parent-v1.md not found');
    }

    public function testEveryActionHasARowWithItsLevelAndFields(): void
    {
        $lines = self::document();
        foreach ((new ActionCatalogue())->all() as $name => $action) {
            $rows = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, "| `$name` |")));
            $this->assertCount(1, $rows, "one table row for $name");
            $cells = array_map('trim', explode('|', trim($rows[0], '| ')));
            preg_match('/^[a-z]+/', $cells[1], $level);
            $this->assertSame($action->level?->value ?? 'never', $level[0] ?? null, "level of $name");
            foreach ($action->fields as $field) {
                $this->assertStringContainsString('`' . $field->name . '`', $cells[2], "$name field {$field->name}");
            }
            $withoutNotes = preg_replace('/\([^)]*\)/', '', $cells[2]);
            $listed = preg_match_all('/`([A-Za-z]+)`/', (string) $withoutNotes, $found);
            $this->assertSame(count($action->fields), $listed, "$name lists exactly its fields");
        }
    }

    public function testTheOptionalMarkerAndNotesMatchTheCatalogue(): void
    {
        $lines = self::document();
        foreach ((new ActionCatalogue())->all() as $name => $action) {
            $rows = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, "| `$name` |")));
            $cells = array_map('trim', explode('|', trim($rows[0], '| ')));
            foreach ($action->fields as $field) {
                $described = $field->describe();
                $remark = preg_match('/`' . $field->name . '`( \(([^)]*)\))?/', $cells[2], $found) === 1 ? ($found[2] ?? '') : null;
                $this->assertNotNull($remark, "$name field {$field->name} is listed");
                if (isset($described['note'])) {
                    $this->assertSame(
                        lcfirst($described['note']),
                        str_replace('`', '', $remark),
                        "$name field {$field->name} carries its note"
                    );
                    continue;
                }
                $this->assertSame(
                    !$described['required'],
                    str_starts_with($remark, 'optional'),
                    "$name field {$field->name} is marked optional exactly when the catalogue says so"
                );
            }
        }
    }
}
