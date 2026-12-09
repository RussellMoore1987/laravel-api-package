<?php

namespace CoreIntegration\LaravelApi;

use CoreIntegration\LaravelApi\Audit\DatabaseAuditLogger;
use CoreIntegration\LaravelApi\Audit\NullAuditLogger;
use CoreIntegration\LaravelApi\Auth\ApiContext;
use CoreIntegration\LaravelApi\Auth\DatabasePermissionResolver;
use CoreIntegration\LaravelApi\Console\CreateClientCommand;
use CoreIntegration\LaravelApi\Console\CreateTokenCommand;
use CoreIntegration\LaravelApi\Console\NotifyExpiringTokensCommand;
use CoreIntegration\LaravelApi\Console\PruneCommand;
use CoreIntegration\LaravelApi\Console\RevokeTokenCommand;
use CoreIntegration\LaravelApi\Console\RotateTokenCommand;
use CoreIntegration\LaravelApi\Contracts\AuditLogger;
use CoreIntegration\LaravelApi\Contracts\PermissionResolver;
use CoreIntegration\LaravelApi\Http\ErrorRenderer;
use CoreIntegration\LaravelApi\Resources\ResourceRegistry;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use CoreIntegration\LaravelApi\Support\SchemaInspector;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler as FoundationHandler;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Throwable;

class LaravelApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/core-api.php', 'core-api');

        $this->app->singleton(ApiConfig::class, fn (Application $app) => new ApiConfig($app->make(Repository::class)));
        $this->app->singleton(SchemaInspector::class);
        $this->app->singleton(ResourceRegistry::class);

        $this->app->bind(PermissionResolver::class, function (Application $app) {
            $class = $app->make(ApiConfig::class)->get('permissions.resolver');

            return $app->make(is_string($class) ? $class : DatabasePermissionResolver::class);
        });

        $this->app->bind(AuditLogger::class, function (Application $app) {
            $driver = $app->make(ApiConfig::class)->get('audit.driver', 'database');

            return match (true) {
                $driver === 'null' => $app->make(NullAuditLogger::class),
                is_string($driver) && is_a($driver, AuditLogger::class, true) => $app->make($driver),
                default => $app->make(DatabaseAuditLogger::class),
            };
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/core-api.php' => config_path('core-api.php')], 'core-api-config');
        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'core-api-migrations');

        if ($this->app->make(ApiConfig::class)->bool('migrations.load', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->make(ApiConfig::class)->bool('routes.enabled', true) && ! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        }

        $this->renderUnexpectedExceptionsAsJson();

        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateClientCommand::class,
                CreateTokenCommand::class,
                RotateTokenCommand::class,
                RevokeTokenCommand::class,
                NotifyExpiringTokensCommand::class,
                PruneCommand::class,
            ]);
        }
    }

    /**
     * Routing converts exceptions into responses where they are thrown, so package middleware never sees them.
     * Requests that entered the package's middleware are therefore rendered in the documented error shape here.
     */
    private function renderUnexpectedExceptionsAsJson(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (! $handler instanceof FoundationHandler) {
                return;
            }

            $handler->renderable(function (Throwable $exception, Request $request) {
                if (! $request->attributes->has(ApiContext::ATTRIBUTE)) {
                    return null;
                }

                return $this->app->make(ErrorRenderer::class)->render($exception, report: false);
            });
        });
    }
}
