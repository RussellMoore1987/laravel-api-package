<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Support\ListSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ListSplitterTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('cases')]
    public function test_it_splits_on_unescaped_commas(string $input, array $expected): void
    {
        $this->assertSame($expected, ListSplitter::split($input));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function cases(): array
    {
        return [
            'simple' => ['a,b,c', ['a', 'b', 'c']],
            'single' => ['abc', ['abc']],
            'empty' => ['', ['']],
            'empty items' => ['a,,b', ['a', '', 'b']],
            'escaped comma' => ['a\\,b,c', ['a,b', 'c']],
            'escaped backslash' => ['a\\\\,b', ['a\\', 'b']],
            'lone backslash is literal' => ['a\\b,c', ['a\\b', 'c']],
            'trailing backslash' => ['a\\', ['a\\']],
        ];
    }

    public function test_escape_round_trips(): void
    {
        $values = ['plain', 'with,comma', 'back\\slash', 'both,\\,'];
        $joined = implode(',', array_map(ListSplitter::escape(...), $values));

        $this->assertSame($values, ListSplitter::split($joined));
    }
}
