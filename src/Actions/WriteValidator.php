<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Factory;

/** Validates write payloads: only writable fields are accepted, everything else is rejected (no silent mass assignment). */
class WriteValidator
{
    public function __construct(
        private readonly RuleBuilder $rules,
        private readonly Factory $validation,
    ) {}

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed> validated data limited to writable fields
     */
    public function validate(ResourceContext $resource, array $data, string $mode, ?Model $record = null): array
    {
        $unwritable = [];

        foreach (array_keys($data) as $key) {
            if (! is_string($key) || ! $resource->permission->canWrite($key)) {
                $unwritable[(string) $key] = ['This field is not writable.'];
            }
        }

        if ($unwritable !== []) {
            throw new ValidationFailedException($unwritable);
        }

        $validator = $this->validation->make($data, $this->rules->build($resource->definition, $resource->permission->writable, $mode, $record));

        if ($validator->fails()) {
            throw new ValidationFailedException($validator->errors()->toArray());
        }

        return $validator->validated();
    }
}
