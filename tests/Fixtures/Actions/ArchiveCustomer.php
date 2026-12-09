<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Actions;

use CoreIntegration\LaravelApi\Contracts\CustomAction;
use CoreIntegration\LaravelApi\Resources\CustomActionContext;

class ArchiveCustomer implements CustomAction
{
    public function handle(CustomActionContext $context): mixed
    {
        $record = $context->record;
        $record->forceFill(['status' => 'archived', 'notes' => $context->input['reason'] ?? null])->save();

        return $record->fresh();
    }
}
