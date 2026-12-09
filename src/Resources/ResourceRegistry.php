<?php

namespace CoreIntegration\LaravelApi\Resources;

use CoreIntegration\LaravelApi\Exceptions\InvalidConfigurationException;
use CoreIntegration\LaravelApi\Exceptions\NotFoundException;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Support\Str;

/** Lookup of exposed resources. Definitions are built lazily and cached for the process lifetime. */
class ResourceRegistry
{
    /** @var array<string, ResourceDefinition> */
    private array $built = [];

    /** @var array<string, ResourceDefinition> */
    private array $adHoc = [];

    public function __construct(
        private readonly ApiConfig $config,
        private readonly ResourceFactory $factory,
    ) {}

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->specs()));
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->specs());
    }

    public function get(string $name): ResourceDefinition
    {
        $specs = $this->specs();

        if (! array_key_exists($name, $specs)) {
            throw NotFoundException::because('resource', "The resource '{$name}' does not exist.");
        }

        return $this->built[$name] ??= $this->factory->build($name, $specs[$name]);
    }

    /** Resolves the exposure rules of a related model (relationships must target an exposed resource). */
    public function forModel(string $modelClass): ?ResourceDefinition
    {
        foreach ($this->specs() as $name => $spec) {
            $class = is_array($spec) ? ($spec['model'] ?? null) : $spec;

            if ($class === $modelClass) {
                return $this->get((string) $name);
            }
        }

        if ($this->config->unsafeModeOn()) {
            $name = Str::camel(Str::plural(class_basename($modelClass)));

            return $this->adHoc[$modelClass] ??= $this->factory->build($name, ['model' => $modelClass]);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function specs(): array
    {
        $models = $this->config->get('models', []);

        if (! is_array($models)) {
            throw new InvalidConfigurationException("'core-api.models' must be an array.");
        }

        return $models;
    }
}
