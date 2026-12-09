<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class RevokeTokenCommand extends Command
{
    protected $signature = 'core-api:token:revoke {token : Token id}';

    protected $description = 'Revoke an API token immediately.';

    public function handle(ApiTokenManager $tokens): int
    {
        $token = PersonalAccessToken::query()->find($this->argument('token'));

        if ($token === null) {
            $this->error('Token not found.');

            return self::FAILURE;
        }

        $tokens->revoke($token);
        $this->info('Token revoked.');

        return self::SUCCESS;
    }
}
