<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Actions;

use CoreIntegration\LaravelApi\Contracts\CustomAction;
use CoreIntegration\LaravelApi\Resources\CustomActionContext;
use CoreIntegration\LaravelApi\Tests\Fixtures\Models\Customer;

class MergeDuplicates implements CustomAction
{
    public function handle(CustomActionContext $context): mixed
    {
        $duplicate = Customer::query()->findOrFail($context->input['duplicateCustomerId']);
        $duplicate->delete();

        return ['merged' => true, 'primaryCustomerId' => $context->input['primaryCustomerId'], 'actor' => $context->actor->type];
    }
}
