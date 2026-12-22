<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A call of submitWithUiState with a confirm message must be written as `return submitWithUiState(`.
 * Without the return, Cancel in the confirm dialog still submits the form.
 */
final class ConfirmSubmitReturnTest extends TestCase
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
    public function testConfirmCallsReturnTheHandlerResult(string $file): void
    {
        $source = (string) file_get_contents($file);
        // The first argument is `this` (no commas or parentheses); a second argument starts after a comma.
        $calls = preg_match_all('#submitWithUiState\(\s*[^,)]+,#', $source, $matches, PREG_OFFSET_CAPTURE);
        $this->assertIsInt($calls);

        foreach ($matches[0] as [$call, $offset]) {
            $before = substr($source, 0, $offset);
            $this->assertMatchesRegularExpression(
                '#return\s+$#',
                $before,
                basename($file) . ': confirm call without return: ' . $call
            );
        }
    }
}
