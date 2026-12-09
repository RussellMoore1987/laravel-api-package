<?php

namespace CoreIntegration\LaravelApi\Auth;

use CoreIntegration\LaravelApi\Exceptions\TooManyRequestsException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/** Durable daily and monthly request counters (UTC periods). Unlimited periods are still counted. */
class QuotaManager
{
    private const TABLE = 'core_api_quota_usage';

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @throws TooManyRequestsException when a limited period is exhausted */
    public function consume(string $actorKey, ?int $dailyLimit, ?int $monthlyLimit): QuotaStatus
    {
        $now = Carbon::now('UTC');

        $periods = [
            'month' => [$monthlyLimit, $now->copy()->startOfMonth(), $now->copy()->startOfMonth()->addMonth()],
            'day' => [$dailyLimit, $now->copy()->startOfDay(), $now->copy()->startOfDay()->addDay()],
        ];

        $statuses = [];

        foreach ($periods as $period => [$limit, $start, $resetAt]) {
            $this->db->table(self::TABLE)->insertOrIgnore([
                'actor_key' => $actorKey,
                'period' => $period,
                'period_start' => $start->toDateString(),
                'used' => 0,
            ]);

            $query = $this->db->table(self::TABLE)->where([
                'actor_key' => $actorKey,
                'period' => $period,
                'period_start' => $start->toDateString(),
            ]);

            if ($limit !== null) {
                $query->where('used', '<', $limit);
            }

            if ($query->increment('used') === 0) {
                throw new TooManyRequestsException(
                    ['quota' => ['The API quota has been exceeded.']],
                    ['Retry-After' => (string) max(1, (int) $now->diffInSeconds($resetAt, false))],
                );
            }

            $used = (int) $this->db->table(self::TABLE)->where([
                'actor_key' => $actorKey,
                'period' => $period,
                'period_start' => $start->toDateString(),
            ])->value('used');

            $statuses[$period] = new QuotaStatus($limit, $used, $resetAt);
        }

        return $this->tightest($statuses);
    }

    /** The limited period with the least remaining allowance, else the daily usage. */
    private function tightest(array $statuses): QuotaStatus
    {
        $limited = array_filter($statuses, fn (QuotaStatus $s) => $s->limit !== null);

        if ($limited === []) {
            return $statuses['day'];
        }

        usort($limited, fn (QuotaStatus $a, QuotaStatus $b) => $a->remaining() <=> $b->remaining());

        return $limited[0];
    }
}
