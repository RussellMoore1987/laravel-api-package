<?php

namespace CoreIntegration\LaravelApi\Execution;

use CoreIntegration\LaravelApi\Request\IncludeSpec;
use CoreIntegration\LaravelApi\Request\InternalRequest;

/** A rough cost estimate used to reject abusive requests before they reach the database. */
class ComplexityCalculator
{
    public function score(InternalRequest $request): int
    {
        $score = 1 + $request->filters->count() + count($request->items) + (2 * count($request->methodCalls));

        foreach ($request->includes as $include) {
            $score += $this->includeCost($include);
        }

        return $score;
    }

    private function includeCost(IncludeSpec $include): int
    {
        $cost = 5 + $include->filters->count();

        foreach ($include->children as $child) {
            $cost += $this->includeCost($child);
        }

        return $cost;
    }
}
