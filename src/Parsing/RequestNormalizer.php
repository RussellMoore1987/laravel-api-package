<?php

namespace CoreIntegration\LaravelApi\Parsing;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Request\BulkItem;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;
use CoreIntegration\LaravelApi\Request\Filter\FilterNode;
use CoreIntegration\LaravelApi\Request\IncludeSpec;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use CoreIntegration\LaravelApi\Request\OrderBy;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Support\ListSplitter;

/** Normalizes the property bag of one request (REST or Context) into an InternalRequest. */
class RequestNormalizer
{
    /** Names that are controls rather than shorthand filters (Context API spec section 5, plus package additions). */
    public const RESERVED = [
        'resource', 'action', 'id', 'data', 'fields', 'columns', 'include', 'relationships', 'orderBy', 'sort',
        'limit', 'page', 'perPage', 'offset', 'single', 'filters', 'bulk', 'allOrNothing',
        'ids', 'filter', 'and', 'or', 'whereHas', 'methodCalls', 'trashed', 'customAction', 'replace',
    ];

    private const INCLUDE_RESERVED = ['columns', 'fields', 'orderBy', 'sort', 'include', 'relationships', 'filter', 'filters', 'and', 'or'];

    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/';

    private const SEGMENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(
        private readonly FilterParser $filters,
        private readonly ApiConfig $config,
    ) {}

    /** @param array<string, mixed> $raw */
    public function normalize(string $name, array $raw, string $transport = InternalRequest::TRANSPORT_CONTEXT): InternalRequest
    {
        $resource = $raw['resource'] ?? $name;

        if (! is_string($resource) || preg_match(self::NAME_PATTERN, $resource) !== 1) {
            throw BadRequestException::because('resource', 'The resource must be a valid resource name.');
        }

        $action = $this->action($raw);
        $bulk = $this->bool($raw, 'bulk', false);

        $data = $raw['data'] ?? [];
        if (! is_array($data)) {
            throw BadRequestException::because('data', 'The data must be an object.');
        }

        $items = [];
        if ($bulk) {
            $items = $this->bulkItems($action, $raw, $data);
            $data = [];
        } elseif ($data !== [] && array_is_list($data)) {
            throw ValidationFailedException::because('data', "A list of records requires 'bulk': true.");
        }

        $id = $raw['id'] ?? null;
        if ($id !== null && ! is_scalar($id)) {
            throw BadRequestException::because('id', 'The id must be a scalar value.');
        }

        $customAction = $raw['customAction'] ?? null;
        if ($action === Action::Custom && (! is_string($customAction) || preg_match(self::NAME_PATTERN, $customAction) !== 1)) {
            throw ValidationFailedException::because('customAction', 'A custom action requires a valid customAction name.');
        }

        $trashed = $raw['trashed'] ?? null;
        if ($trashed !== null && ! in_array($trashed, ['with', 'only'], true)) {
            throw ValidationFailedException::because('trashed', "The trashed option must be 'with' or 'only'.");
        }

        return new InternalRequest(
            name: $name,
            resource: $resource,
            action: $action,
            id: $id,
            data: $data,
            columns: $this->columns($raw['columns'] ?? $raw['fields'] ?? null),
            filters: $this->rootFilters($raw),
            includes: $this->includes($raw['include'] ?? null, $raw['relationships'] ?? null),
            orderBy: $this->orderBy($raw['orderBy'] ?? $raw['sort'] ?? null),
            page: $this->int($raw, 'page', 1),
            perPage: $this->int($raw, 'perPage', 1),
            limit: $this->int($raw, 'limit', 1),
            offset: $this->int($raw, 'offset', 0),
            single: $this->bool($raw, 'single', false),
            bulk: $bulk,
            allOrNothing: $this->bool($raw, 'allOrNothing', true),
            items: $items,
            methodCalls: $this->methodCalls($raw['methodCalls'] ?? null),
            trashed: $trashed,
            customAction: is_string($customAction) ? $customAction : null,
            replace: $this->bool($raw, 'replace', false),
            transport: $transport,
        );
    }

    /** @param array<string, mixed> $raw */
    private function action(array $raw): Action
    {
        if (! isset($raw['action'])) {
            return Action::Read;
        }

        $action = is_string($raw['action']) ? Action::fromInput($raw['action']) : null;

        return $action ?? throw BadRequestException::because('action', 'Unknown action.');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<mixed>  $data
     * @return list<BulkItem>
     */
    private function bulkItems(Action $action, array $raw, array $data): array
    {
        if (! in_array($action, [Action::Create, Action::Update, Action::Delete], true)) {
            throw ValidationFailedException::because('bulk', 'Bulk operations support create, update and delete.');
        }

        $source = $action === Action::Delete ? ($raw['ids'] ?? $data) : $data;

        if (! is_array($source) || $source === [] || ! array_is_list($source)) {
            throw ValidationFailedException::because('data', 'A bulk operation requires a non-empty list.');
        }

        if (count($source) > $this->config->int('limits.max_bulk_items', 100)) {
            throw ValidationFailedException::because('data', 'The bulk operation contains too many items.');
        }

        $items = [];

        foreach ($source as $index => $entry) {
            $items[] = match ($action) {
                Action::Create => $this->bulkCreateItem($index, $entry),
                Action::Update => $this->bulkUpdateItem($index, $entry),
                default => $this->bulkDeleteItem($index, $entry),
            };
        }

        return $items;
    }

    private function bulkCreateItem(int $index, mixed $entry): BulkItem
    {
        if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
            throw ValidationFailedException::because('data', "Bulk item {$index} must be an object.");
        }

        return new BulkItem($index, null, $entry);
    }

    private function bulkUpdateItem(int $index, mixed $entry): BulkItem
    {
        if (! is_array($entry) || ! isset($entry['id']) || ! is_scalar($entry['id']) || ! isset($entry['data']) || ! is_array($entry['data'])) {
            throw ValidationFailedException::because('data', "Bulk update item {$index} must be {id, data}.");
        }

        return new BulkItem($index, $entry['id'], $entry['data']);
    }

    private function bulkDeleteItem(int $index, mixed $entry): BulkItem
    {
        $id = is_array($entry) ? ($entry['id'] ?? null) : $entry;

        if (! is_scalar($id)) {
            throw ValidationFailedException::because('ids', "Bulk delete item {$index} must be an id.");
        }

        return new BulkItem($index, $id);
    }

    /** @return list<string>|null */
    private function columns(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $columns = is_string($raw) ? array_map('trim', explode(',', $raw)) : $raw;

        if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
            throw BadRequestException::because('columns', 'Columns must be a comma separated string or a list.');
        }

        foreach ($columns as $column) {
            if (! is_string($column) || preg_match(self::SEGMENT_PATTERN, $column) !== 1) {
                throw ValidationFailedException::because('columns', 'Columns must be valid column names.');
            }
        }

        return array_values(array_unique($columns));
    }

    /** @return list<OrderBy> */
    private function orderBy(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $tokens = is_string($raw) ? ListSplitter::split($raw) : $raw;

        if (! is_array($tokens) || ! array_is_list($tokens)) {
            throw BadRequestException::because('orderBy', 'orderBy must be a string or a list of strings.');
        }

        $order = [];

        foreach ($tokens as $token) {
            if (! is_string($token)) {
                throw BadRequestException::because('orderBy', 'orderBy entries must be strings.');
            }

            $token = trim($token);
            $direction = 'asc';

            if (str_contains($token, '::')) {
                [$token, $suffix] = explode('::', $token, 2);
                $direction = strtolower(trim($suffix));
            } elseif (str_starts_with($token, '-')) {
                $token = substr($token, 1);
                $direction = 'desc';
            }

            if (preg_match(self::SEGMENT_PATTERN, $token) !== 1 || ! in_array($direction, ['asc', 'desc'], true)) {
                throw ValidationFailedException::because('orderBy', 'orderBy must be "column", "column::asc" or "column::desc".');
            }

            $order[] = new OrderBy($token, $direction);
        }

        return $order;
    }

    /** @return list<string> */
    private function methodCalls(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $names = is_string($raw) ? array_map('trim', explode(',', $raw)) : $raw;

        if (! is_array($names) || ! array_is_list($names)) {
            throw BadRequestException::because('methodCalls', 'methodCalls must be a string or a list.');
        }

        foreach ($names as $name) {
            if (! is_string($name) || preg_match(self::SEGMENT_PATTERN, $name) !== 1) {
                throw ValidationFailedException::because('methodCalls', 'Invalid method call name.');
            }
        }

        return array_values(array_unique($names));
    }

    /** @param array<string, mixed> $raw */
    private function int(array $raw, string $key, int $minimum): ?int
    {
        $value = $raw[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if ((! is_int($value) && ! (is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1)) || (int) $value < $minimum) {
            throw ValidationFailedException::because($key, "The {$key} must be an integer of at least {$minimum}.");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $raw */
    private function bool(array $raw, string $key, bool $default): bool
    {
        if (! isset($raw[$key])) {
            return $default;
        }

        $value = filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $value ?? throw BadRequestException::because($key, "The {$key} option must be a boolean.");
    }

    /** @param array<string, mixed> $raw */
    private function rootFilters(array $raw): FilterGroup
    {
        $parts = [];

        $shorthand = array_diff_key($raw, array_flip(self::RESERVED));
        if ($shorthand !== []) {
            $parts[] = $this->filters->parse($shorthand);
        }

        if (isset($raw['filter'])) {
            if (! is_array($raw['filter'])) {
                throw BadRequestException::because('filter', 'filter must be an object.');
            }
            $parts[] = $this->filters->parse($raw['filter']);
        }

        foreach (['and', 'or'] as $group) {
            if (isset($raw[$group])) {
                $parts[] = $this->filters->parse([$group => $raw[$group]]);
            }
        }

        if (isset($raw['filters'])) {
            $parts[] = $this->filters->parse($raw['filters']);
        }

        if (isset($raw['whereHas'])) {
            if (! is_array($raw['whereHas'])) {
                throw BadRequestException::because('whereHas', 'whereHas must be an object.');
            }
            array_push($parts, ...$this->filters->parseWhereHas($raw['whereHas']));
        }

        return $this->combine($parts);
    }

    /** @param list<FilterNode> $parts */
    private function combine(array $parts): FilterGroup
    {
        $parts = array_values(array_filter($parts, fn (FilterNode $p) => ! ($p instanceof FilterGroup && $p->isEmpty())));

        if (count($parts) === 1 && $parts[0] instanceof FilterGroup) {
            return $parts[0];
        }

        return new FilterGroup(FilterGroup::AND, $parts);
    }

    /** @return list<IncludeSpec> */
    private function includes(mixed $include, mixed $relationships): array
    {
        $entries = [];
        $this->collectIncludes($include, '', $entries);

        if ($relationships !== null) {
            $this->collectRelationshipOptions($relationships, '', $entries);
        }

        if ($entries === []) {
            return [];
        }

        $tree = [];

        foreach ($entries as [$path, $options]) {
            $segments = explode('.', (string) $path);

            foreach ($segments as $segment) {
                if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                    throw ValidationFailedException::because('include', 'Invalid relationship name.');
                }
            }

            $this->insertInclude($tree, $segments, $options);
        }

        return $this->toSpecs($tree);
    }

    /**
     * @param  array<string, array{options: array<string, mixed>, children: array<mixed>}>  $tree
     * @param  list<string>  $segments
     * @param  array<string, mixed>  $options
     */
    private function insertInclude(array &$tree, array $segments, array $options): void
    {
        $segment = array_shift($segments);
        $tree[$segment] ??= ['options' => [], 'children' => []];

        if ($segments === []) {
            $tree[$segment]['options'] = array_merge($tree[$segment]['options'], $options);

            return;
        }

        $this->insertInclude($tree[$segment]['children'], $segments, $options);
    }

    /**
     * @param  array<string, array{options: array<string, mixed>, children: array<mixed>}>  $tree
     * @return list<IncludeSpec>
     */
    private function toSpecs(array $tree): array
    {
        $specs = [];

        foreach ($tree as $name => $node) {
            $options = $node['options'];

            $specs[] = new IncludeSpec(
                name: (string) $name,
                columns: $this->columns($options['columns'] ?? $options['fields'] ?? null),
                filters: $this->includeFilters($options),
                orderBy: $this->orderBy($options['orderBy'] ?? $options['sort'] ?? null),
                children: $this->toSpecs($node['children']),
            );
        }

        return $specs;
    }

    /** @param array<string, mixed> $options */
    private function includeFilters(array $options): FilterGroup
    {
        $parts = [];

        $shorthand = array_diff_key($options, array_flip(self::INCLUDE_RESERVED));
        if ($shorthand !== []) {
            $parts[] = $this->filters->parse($shorthand);
        }

        foreach (['filter', 'filters'] as $key) {
            if (isset($options[$key])) {
                $parts[] = $this->filters->parse($options[$key]);
            }
        }

        foreach (['and', 'or'] as $group) {
            if (isset($options[$group])) {
                $parts[] = $this->filters->parse([$group => $options[$group]]);
            }
        }

        return $this->combine($parts);
    }

    /**
     * @param  list<array{0: string, 1: array<mixed>}>  $entries
     */
    private function collectIncludes(mixed $value, string $prefix, array &$entries): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value)) {
            foreach (array_filter(array_map('trim', explode(',', $value)), fn ($p) => $p !== '') as $path) {
                $entries[] = [$prefix.$path, []];
            }

            return;
        }

        if (! is_array($value)) {
            throw BadRequestException::because('include', 'include must be a string, a list or an object.');
        }

        if (array_is_list($value)) {
            foreach ($value as $item) {
                $this->collectIncludes($item, $prefix, $entries);
            }

            return;
        }

        foreach ($value as $path => $spec) {
            $path = $prefix.$path;

            if ($spec === true || $spec === null || $spec === []) {
                $entries[] = [$path, []];

                continue;
            }

            if (! is_array($spec)) {
                throw BadRequestException::because('include', 'Relationship options must be an object.');
            }

            $nested = $spec['include'] ?? null;
            $nestedRelationships = $spec['relationships'] ?? null;
            unset($spec['include'], $spec['relationships']);

            $entries[] = [$path, $spec];
            $this->collectIncludes($nested, $path.'.', $entries);

            if ($nestedRelationships !== null) {
                $this->collectRelationshipOptions($nestedRelationships, $path.'.', $entries);
            }
        }
    }

    /** @param list<array{0: string, 1: array<mixed>}> $entries */
    private function collectRelationshipOptions(mixed $relationships, string $prefix, array &$entries): void
    {
        if (! is_array($relationships) || ($relationships !== [] && array_is_list($relationships))) {
            throw BadRequestException::because('relationships', 'relationships must be an object keyed by relationship name.');
        }

        foreach ($relationships as $path => $options) {
            if (! is_array($options)) {
                throw BadRequestException::because('relationships', 'Relationship options must be an object.');
            }

            $entries[] = [$prefix.$path, $options];
        }
    }
}
