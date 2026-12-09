<?php

namespace CoreIntegration\LaravelApi\Tests\Support;

use CoreIntegration\LaravelApi\Parsing\FilterParser;
use CoreIntegration\LaravelApi\Parsing\RequestNormalizer;
use CoreIntegration\LaravelApi\Parsing\ValueGrammar;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Config\Repository;

/** Builds framework-free collaborators for unit tests. */
final class Factory
{
    /** @param array<string, mixed> $overrides */
    public static function config(array $overrides = []): ApiConfig
    {
        return new ApiConfig(new Repository(['core-api' => $overrides + [
            'maxRelationshipDepth' => 6,
            'limits' => ['max_filter_depth' => 8, 'max_filter_nodes' => 100, 'max_bulk_items' => 100, 'max_includes' => 20],
            'rate_limit' => ['per_minute' => 120],
            'quota' => ['daily' => null, 'monthly' => null],
        ]]));
    }

    /** @param array<string, mixed> $overrides */
    public static function filterParser(array $overrides = []): FilterParser
    {
        return new FilterParser(new ValueGrammar, self::config($overrides));
    }

    /** @param array<string, mixed> $overrides */
    public static function normalizer(array $overrides = []): RequestNormalizer
    {
        return new RequestNormalizer(self::filterParser($overrides), self::config($overrides));
    }
}
