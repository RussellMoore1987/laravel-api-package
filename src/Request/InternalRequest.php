<?php

namespace CoreIntegration\LaravelApi\Request;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Request\Filter\FilterGroup;

/** The transport-independent description of one operation. Produced by REST and Context parsers alike. */
final readonly class InternalRequest
{
    public const TRANSPORT_REST = 'rest';

    public const TRANSPORT_CONTEXT = 'context';

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $columns
     * @param  list<IncludeSpec>  $includes
     * @param  list<OrderBy>  $orderBy
     * @param  list<BulkItem>  $items
     * @param  list<string>  $methodCalls
     */
    public function __construct(
        public string $name,
        public string $resource,
        public Action $action = Action::Read,
        public mixed $id = null,
        public array $data = [],
        public ?array $columns = null,
        public FilterGroup $filters = new FilterGroup,
        public array $includes = [],
        public array $orderBy = [],
        public ?int $page = null,
        public ?int $perPage = null,
        public ?int $limit = null,
        public ?int $offset = null,
        public bool $single = false,
        public bool $bulk = false,
        public bool $allOrNothing = true,
        public array $items = [],
        public array $methodCalls = [],
        public ?string $trashed = null,
        public ?string $customAction = null,
        public bool $replace = false,
        public string $transport = self::TRANSPORT_CONTEXT,
    ) {}

    public function hasId(): bool
    {
        return $this->id !== null;
    }

    /** Paginator mode is used unless only limit/offset were requested. */
    public function usesPaginator(): bool
    {
        return $this->page !== null
            || $this->perPage !== null
            || ($this->limit === null && $this->offset === null);
    }

    public function isMassUpdate(): bool
    {
        return $this->action === Action::Update && ! $this->bulk && ! $this->hasId();
    }
}
