<?php

namespace CoreIntegration\LaravelApi\Auth;

use Carbon\CarbonInterface;
use CoreIntegration\LaravelApi\Events\ApiTokenNearingExpiration;
use CoreIntegration\LaravelApi\Models\ApiClient;
use CoreIntegration\LaravelApi\Models\ApiTokenSetting;
use CoreIntegration\LaravelApi\Support\ApiConfig;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/** Token lifecycle: issue, rotate with overlap, revoke, expiry notices and retention-based cleanup. */
class ApiTokenManager
{
    public function __construct(
        private readonly ApiConfig $config,
        private readonly Dispatcher $events,
    ) {}

    /** @param  array<string, mixed>  $restrictions  an AccessRules document that narrows the permission group */
    public function issue(ApiClient $client, string $name, ?CarbonInterface $expiresAt = null, array $restrictions = []): IssuedToken
    {
        $new = $client->createToken($name, ['*'], $expiresAt);

        ApiTokenSetting::query()->create([
            'token_id' => $new->accessToken->getKey(),
            'restrictions' => $restrictions === [] ? null : $restrictions,
        ]);

        return new IssuedToken($new->plainTextToken, $new->accessToken);
    }

    /** Creates a replacement and lets the old token live on for a short overlap period. */
    public function rotate(PersonalAccessToken $old, ?CarbonInterface $newExpiresAt = null, ?int $overlapMinutes = null): IssuedToken
    {
        $client = $old->tokenable;

        if (! $client instanceof ApiClient) {
            throw new \InvalidArgumentException('Only API client tokens can be rotated.');
        }

        $setting = ApiTokenSetting::query()->where('token_id', $old->getKey())->first();
        $issued = $this->issue($client, (string) $old->getAttribute('name'), $newExpiresAt, $setting->restrictions ?? []);

        ApiTokenSetting::query()->where('token_id', $issued->token->getKey())->update(['rotated_from_token_id' => $old->getKey()]);

        $overlapEnds = now()->addMinutes($overlapMinutes ?? $this->config->int('tokens.rotation_overlap_minutes', 60));

        $expiresAt = $old->getAttribute('expires_at');

        if ($expiresAt === null || Carbon::parse($expiresAt)->greaterThan($overlapEnds)) {
            $old->forceFill(['expires_at' => $overlapEnds])->save();
        }

        return $issued;
    }

    public function revoke(PersonalAccessToken $token): void
    {
        ApiTokenSetting::query()->updateOrCreate(['token_id' => $token->getKey()], ['revoked_at' => now()]);

        $token->forceFill(['expires_at' => now()])->save();
    }

    /**
     * Dispatches ApiTokenNearingExpiration once per token.
     *
     * @return Collection<int, PersonalAccessToken>
     */
    public function notifyExpiring(int $days): Collection
    {
        $notified = PersonalAccessToken::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays($days))
            ->get()
            ->filter(function (PersonalAccessToken $token) {
                $setting = ApiTokenSetting::query()->where('token_id', $token->getKey())->first();

                return $setting === null || ($setting->revoked_at === null && $setting->expiry_notified_at === null);
            })
            ->values();

        foreach ($notified as $token) {
            $this->events->dispatch(new ApiTokenNearingExpiration($token));
            ApiTokenSetting::query()->updateOrCreate(['token_id' => $token->getKey()], ['expiry_notified_at' => now()]);
        }

        return $notified;
    }

    /** Deletes tokens that expired or were revoked more than $retentionYears ago. Tokens without an expiry are never touched. */
    public function prune(int $retentionYears): int
    {
        $cutoff = now()->subYears($retentionYears);

        $ids = PersonalAccessToken::query()->where('expires_at', '<', $cutoff)->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        ApiTokenSetting::query()->whereIn('token_id', $ids)->delete();

        return PersonalAccessToken::query()->whereIn('id', $ids)->delete();
    }
}
