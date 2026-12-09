<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Auth\Actor;
use Illuminate\Database\Eloquent\Model;

final readonly class CustomActionContext
{
    /** @param array<string, mixed> $input validated input */
    public function __construct(
        public ResourceDefinition $resource,
        public ?Model $record,
        public array $input,
        public Actor $actor,
    ) {}
}
