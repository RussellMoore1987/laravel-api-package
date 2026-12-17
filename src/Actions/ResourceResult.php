<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** The outcome of one request, independent of transport. */
final readonly class ResourceResult
{
    /**
     * @param  array<string, list<string>>|null  $errors
     * @param  array<string, mixed>|null  $pagination
     * @param  array<string, mixed>|null  $summary  bulk summary
     */
    public function __construct(
        public string $name,
        public string $resource,
        public bool $success,
        public int $status = 200,
        public mixed $data = null,
        public ?array $errors = null,
        public ?array $pagination = null,
        public ?array $summary = null,
        public bool $withData = true,
        public bool $noContent = false,
        public ?Action $action = null,
        public ResultKind $kind = ResultKind::Record,
    ) {}

    public static function failed(string $name, string $resource, ApiException $exception, ?Action $action = null): self
    {
        return new self($name, $resource, false, $exception->status(), null, $exception->errors(), action: $action);
    }

    /** @return array<string, mixed> */
    public static function paginationOf(LengthAwarePaginator $paginator): array
    {
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();

        return [
            'currentPage' => $current,
            'perPage' => $paginator->perPage(),
            'totalItems' => $paginator->total(),
            'lastPage' => $last,
            'previousPage' => $current > 1 ? min($current - 1, $last) : null,
            'nextPage' => $current < $last ? $current + 1 : null,
        ];
    }

    /** Shape visible to "@name.path" references from other Context requests. */
    public function toReference(): array
    {
        return ['success' => $this->success, $this->kind->value => $this->data];
    }

    public function with(?bool $withData = null, ?bool $noContent = null): self
    {
        return new self(
            $this->name, $this->resource, $this->success, $this->status, $this->data, $this->errors,
            $this->pagination, $this->summary, $withData ?? $this->withData, $noContent ?? $this->noContent, $this->action, $this->kind,
        );
    }
}
