<?php

namespace CoreIntegration\LaravelApi\Support;

/** Splits compact list values ("a,b,c") honouring "\," and "\\" escapes. */
final class ListSplitter
{
    /** @return list<string> */
    public static function split(string $value): array
    {
        $items = [];
        $current = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if ($char === '\\' && $i + 1 < $length && ($value[$i + 1] === ',' || $value[$i + 1] === '\\')) {
                $current .= $value[++$i];

                continue;
            }

            if ($char === ',') {
                $items[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $items[] = $current;

        return $items;
    }

    /** Escapes a single value so it can be embedded in a compact list. */
    public static function escape(string $value): string
    {
        return strtr($value, [',' => '\\,', '\\' => '\\\\']);
    }
}
