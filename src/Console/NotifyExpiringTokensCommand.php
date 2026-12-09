<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Console\Command;

class NotifyExpiringTokensCommand extends Command
{
    protected $signature = 'core-api:tokens:notify-expiring {--days= : Notify for tokens expiring within this many days}';

    protected $description = 'Dispatch ApiTokenNearingExpiration events so administrators can rotate tokens.';

    public function handle(ApiTokenManager $tokens, ApiConfig $config): int
    {
        $days = $this->option('days') !== null ? (int) $this->option('days') : $config->int('tokens.expiry_notice_days', 14);

        $count = $tokens->notifyExpiring($days)->count();
        $this->info("Dispatched {$count} expiry notice(s).");

        return self::SUCCESS;
    }
}
