<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use CoreIntegration\LaravelApi\Models\ApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class CreateTokenCommand extends Command
{
    protected $signature = 'core-api:token:create {client : API client id} {name : Token name} {--expires= : Expiry date/time}';

    protected $description = 'Issue an API token for a client. The token is displayed once.';

    public function handle(ApiTokenManager $tokens): int
    {
        $client = ApiClient::query()->find($this->argument('client'));

        if ($client === null) {
            $this->error('API client not found.');

            return self::FAILURE;
        }

        try {
            $expires = $this->option('expires') ? Carbon::parse((string) $this->option('expires')) : null;
        } catch (Throwable) {
            $this->error('Invalid --expires value.');

            return self::FAILURE;
        }

        $issued = $tokens->issue($client, (string) $this->argument('name'), $expires);

        $this->info('Token created. Copy it now; it will not be shown again:');
        $this->line($issued->plainText);

        return self::SUCCESS;
    }
}
