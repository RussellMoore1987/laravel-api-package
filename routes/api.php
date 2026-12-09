<?php

use CoreIntegration\LaravelApi\Http\Controllers\ContextController;
use CoreIntegration\LaravelApi\Http\Controllers\ResourceController;
use CoreIntegration\LaravelApi\Http\Middleware\AuditRequests;
use CoreIntegration\LaravelApi\Http\Middleware\Authenticate;
use CoreIntegration\LaravelApi\Http\Middleware\EnforceQuota;
use CoreIntegration\LaravelApi\Http\Middleware\EnforceRateLimit;
use CoreIntegration\LaravelApi\Http\Middleware\HandleApiExceptions;
use CoreIntegration\LaravelApi\Http\Middleware\HandleIdempotency;
use Illuminate\Support\Facades\Route;

$config = config('core-api');
$versions = array_map('preg_quote', array_map('strval', array_keys((array) ($config['versions'] ?? ['v1' => []]))));

$middleware = [
    HandleApiExceptions::class,
    AuditRequests::class,
    ...(array) ($config['middleware'] ?? []),
    Authenticate::class,
    EnforceRateLimit::class,
    EnforceQuota::class,
    HandleIdempotency::class,
];

Route::prefix(trim((string) ($config['routes']['prefix'] ?? 'api'), '/').'/{version}')
    ->where(['version' => implode('|', $versions), 'resource' => '[A-Za-z][A-Za-z0-9_]*', 'id' => '[^/]+', 'action' => '[A-Za-z][A-Za-z0-9_]*'])
    ->middleware($middleware)
    ->name('core-api.')
    ->group(function () use ($config) {
        Route::post(trim((string) ($config['routes']['context_path'] ?? 'context'), '/'), ContextController::class)->name('context');

        Route::post('{resource}/bulk', [ResourceController::class, 'bulkStore'])->name('bulk.store');
        Route::patch('{resource}/bulk', [ResourceController::class, 'bulkUpdate'])->name('bulk.update');
        Route::delete('{resource}/bulk', [ResourceController::class, 'bulkDestroy'])->name('bulk.destroy');

        Route::post('{resource}/actions/{action}', [ResourceController::class, 'collectionAction'])->name('actions.collection');
        Route::post('{resource}/{id}/actions/{action}', [ResourceController::class, 'recordAction'])->name('actions.record');
        Route::post('{resource}/{id}/restore', [ResourceController::class, 'restore'])->name('restore');

        Route::get('{resource}', [ResourceController::class, 'index'])->name('index');
        Route::post('{resource}', [ResourceController::class, 'store'])->name('store');
        Route::get('{resource}/{id}', [ResourceController::class, 'show'])->name('show');
        Route::patch('{resource}/{id}', [ResourceController::class, 'update'])->name('update');
        Route::delete('{resource}/{id}', [ResourceController::class, 'destroy'])->name('destroy');

        if (($config['rest']['enable_put'] ?? true) === true) {
            Route::put('{resource}/{id}', [ResourceController::class, 'replace'])->name('replace');
        }
    });
