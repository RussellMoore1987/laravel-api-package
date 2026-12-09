<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Contracts\CustomAction;

final readonly class CustomActionDefinition
{
    public const SCOPE_RECORD = 'record';

    public const SCOPE_COLLECTION = 'collection';

    /**
     * @param  class-string<CustomAction>  $handler
     * @param  array<string, mixed>  $rules
     */
    public function __construct(
        public string $name,
        public string $handler,
        public string $scope = self::SCOPE_RECORD,
        public array $rules = [],
    ) {}

    public function isRecordScoped(): bool
    {
        return $this->scope === self::SCOPE_RECORD;
    }
}
