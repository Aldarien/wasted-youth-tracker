<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards every POST form in the Twig views: each must call csrf_field() inside the form.
 * New forms added by any feature fail here until they include the field.
 */
final class FormsHaveCsrfFieldTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function views(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/resources/views/*.twig') ?: [] as $file) {
            $out[basename($file)] = [$file];
        }
        return $out;
    }

    #[DataProvider('views')]
    public function testEveryPostFormHasTheCsrfField(string $file): void
    {
        $source = (string) file_get_contents($file);
        $count = preg_match_all('#<form\b[^>]*>(.*?)</form>#is', $source, $forms, PREG_SET_ORDER);
        $this->assertSame(
            preg_match_all('#<form\b#i', $source),
            $count,
            basename($file) . ': unbalanced <form> tags'
        );
        foreach ($forms as $form) {
            if (preg_match('#method\s*=\s*["\']?post#i', $form[0]) !== 1) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '#\{\{\s*csrf_field\(\)\s*\}\}#',
                $form[0],
                basename($file) . ': POST form without csrf_field(): ' . substr($form[0], 0, 100)
            );
        }
    }
}
