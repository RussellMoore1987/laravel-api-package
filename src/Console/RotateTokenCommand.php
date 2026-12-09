<?php

namespace CoreIntegration\LaravelApi\Console;

use CoreIntegration\LaravelApi\Auth\ApiTokenManager;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class RotateTokenCommand extends Command
{
    protected $signature = 'core-api:token:rotate {token : Token id} {--overlap= : Minutes the old token stays valid}';

    protected $description = 'Issue a replacement token and let the old one expire after an overlap period.';

    public function handle(ApiTokenManager $tokens): int
    {
        $token = PersonalAccessToken::query()->find($this->argument('token'));

        if ($token === null) {
            $this->error('Token not found.');

            return self::FAILURE;
        }

        $overlap = $this->option('overlap') !== null ? (int) $this->option('overlap') : null;
        $issued = $tokens->rotate($token, null, $overlap);

        $this->info('Replacement token created. Copy it now; it will not be shown again:');
        $this->line($issued->plainText);

        return self::SUCCESS;
    }
}
