<?php

namespace CoreIntegration\LaravelApi\Actions;

use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\ApiException;
use CoreIntegration\LaravelApi\Query\ResourceContext;
use CoreIntegration\LaravelApi\Request\InternalRequest;
use Throwable;

/** Runs a list of single-record operations, either all-or-nothing (transaction) or with per-item results. */
class BulkAction
{
    private const ROLLED_BACK = 'The item was not applied because the bulk operation was rolled back.';

    /** @param  callable(InternalRequest): ResourceResult  $runSingle */
    public function handle(InternalRequest $request, ResourceContext $resource, ApiContext $api, callable $runSingle): ResourceResult
    {
        $connection = $resource->definition->newModel()->getConnection();
        $auditOffset = $api->audit->count();

        $items = [];
        $firstFailure = null;
        $transactional = $request->allOrNothing;

        if ($transactional) {
            $connection->beginTransaction();
        }

        try {
            foreach ($request->items as $item) {
                try {
                    $result = $runSingle(new InternalRequest(
                        name: $request->name,
                        resource: $request->resource,
                        action: $request->action,
                        id: $item->id,
                        data: $item->data,
                        bulk: true,
                        transport: $request->transport,
                    ));

                    $items[] = ['index' => $item->index, 'success' => true, 'record' => $result->data];
                } catch (ApiException $exception) {
                    $firstFailure ??= $exception;
                    $items[] = ['index' => $item->index, 'success' => false, 'errors' => $exception->errors()];

                    if ($transactional) {
                        break;
                    }
                }
            }
        } catch (Throwable $exception) {
            if ($transactional) {
                $connection->rollBack();
            }

            throw $exception;
        }

        if ($transactional) {
            $firstFailure === null ? $connection->commit() : $connection->rollBack();
        }

        if ($transactional && $firstFailure !== null) {
            $items = $this->markRolledBack($items, $request);
            $api->audit->markFailedFrom($auditOffset);
        }

        $failed = count(array_filter($items, fn (array $item) => ! $item['success']));
        $total = count($request->items);

        return new ResourceResult(
            name: $request->name,
            resource: $request->resource,
            success: $failed === 0,
            status: $this->status($request, $firstFailure, $failed, $total),
            data: $items,
            summary: [
                'total' => $total,
                'successful' => $total - $failed,
                'failed' => $failed,
                'allOrNothing' => $request->allOrNothing,
            ],
            action: $request->action,
            kind: ResultKind::Records,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function markRolledBack(array $items, InternalRequest $request): array
    {
        $byIndex = [];

        foreach ($items as $item) {
            $byIndex[$item['index']] = $item['success']
                ? ['index' => $item['index'], 'success' => false, 'errors' => ['transaction' => [self::ROLLED_BACK]]]
                : $item;
        }

        foreach ($request->items as $item) {
            $byIndex[$item->index] ??= ['index' => $item->index, 'success' => false, 'errors' => ['transaction' => [self::ROLLED_BACK]]];
        }

        ksort($byIndex);

        return array_values($byIndex);
    }

    private function status(InternalRequest $request, ?ApiException $firstFailure, int $failed, int $total): int
    {
        if ($failed === 0) {
            return $request->action === Action::Create ? 201 : 200;
        }

        if ($request->allOrNothing || $failed === $total) {
            return $firstFailure?->status() ?? 422;
        }

        return 200;
    }
}
