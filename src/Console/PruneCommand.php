<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Models\AuditLog;
use CoreIntegration\LaravelApi\Models\IdempotencyKey;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneCommand extends Command
{
    protected $signature = 'core-api:prune';

    protected $description = 'Apply retention policies: expired tokens, expired idempotency keys, old audit logs and quota counters.';

    public function handle(ApiTokenManager $tokens, ApiConfig $config): int
    {
        $tokenCount = $tokens->prune($config->int('tokens.retention_years', 2));
        $keyCount = IdempotencyKey::query()->where('expires_at', '<', now())->delete();

        $auditCount = 0;
        $retentionDays = $config->nullableInt('audit.retention_days');

        if ($retentionDays !== null) {
            $auditCount = AuditLog::query()->where('requested_at', '<', now()->subDays($retentionDays))->delete();
        }

        $quotaCount = DB::table('core_api_quota_usage')->where('period_start', '<', now()->subMonths(13)->toDateString())->delete();

        $this->info("Pruned {$tokenCount} token(s), {$keyCount} idempotency key(s), {$auditCount} audit log(s), {$quotaCount} quota counter(s).");

        return self::SUCCESS;
    }
}
