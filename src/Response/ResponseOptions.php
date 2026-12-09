<?php

namespace CoreIntegration\LaravelApi\Response;

use CoreIntegration\LaravelApi\Enums\ResponseMode;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Support\ListSplitter;

/** The base response preset plus optional extra metadata sections. */
final readonly class ResponseOptions
{
    public const META_SECTIONS = ['form', 'columns', 'endpoint', 'defaultParameters'];

    /** @param list<string> $meta */
    public function __construct(
        public ResponseMode $mode,
        public array $meta = [],
    ) {}

    /**
     * "responseMode" may be one preset, or a list such as ["dataOnlySlim", "formData"]:
     * the first is the base preset, the others contribute their metadata sections.
     */
    public static function fromInput(mixed $mode, mixed $meta, ResponseMode $default): self
    {
        $modes = $mode === null ? [] : (is_array($mode) ? $mode : ListSplitter::split((string) $mode));
        $sections = [];
        $base = $default;

        foreach (array_values($modes) as $index => $name) {
            $parsed = is_string($name) ? ResponseMode::tryFrom(trim($name)) : null;

            if ($parsed === null) {
                throw ValidationFailedException::because('responseMode', 'Unknown response mode.');
            }

            if ($index === 0) {
                $base = $parsed;
            } else {
                $sections = [...$sections, ...$parsed->metaSections()];
            }
        }

        if ($meta !== null) {
            $names = is_array($meta) ? $meta : ListSplitter::split((string) $meta);

            foreach ($names as $name) {
                if (! is_string($name) || ! in_array(trim($name), self::META_SECTIONS, true)) {
                    throw ValidationFailedException::because('responseMeta', 'Unknown responseMeta section.');
                }

                $sections[] = trim($name);
            }
        }

        return new self($base, array_values(array_unique($sections)));
    }

    /** @return list<string> */
    public function sections(): array
    {
        return array_values(array_unique([...$this->mode->metaSections(), ...$this->meta]));
    }
}
