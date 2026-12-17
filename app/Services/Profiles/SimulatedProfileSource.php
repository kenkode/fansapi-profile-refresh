<?php

namespace App\Services\Profiles;

use Illuminate\Support\Facades\Redis;

/**
 * A fake upstream that behaves like the incident, shared by all workers through Redis:
 *   - each profile starts at likes 120,000, revision 10, and sometimes changes (revision + 1)
 *   - after N calls in total, the format changes from {likes} to {profile: {likes}}
 *   - random HTTP 429 with no Retry-After (much more often for the busy account)
 *   - random HTTP 500 with an empty body
 *   - random answers from a lagging replica (the previous revision), so responses arrive out of order
 *   - the busy account is slow, so its jobs hold workers longer
 */
final class SimulatedProfileSource implements ProfileSource
{
    public const PREFIX = 'sim:upstream:';

    public function fetch(string $username, string $account = 'default'): UpstreamResponse
    {
        $c = config('fansapi.simulated');
        $busy = $account === $c['busy_account'];

        usleep(($busy ? $c['busy_latency_ms'] : $c['latency_ms']) * 1000);

        $calls = (int) Redis::incr(self::PREFIX.'calls');

        if ($this->chance($busy ? $c['busy_rate_429'] : $c['rate_429'])) {
            return new UpstreamResponse(429, null);            // no Retry-After on purpose
        }

        if ($this->chance($c['rate_500'])) {
            return new UpstreamResponse(500, null);            // empty body
        }

        [$current, $previous] = $this->advance($username, $c['rate_bump']);

        $served = ($previous !== null && $this->chance($c['rate_stale'])) ? $previous : $current;

        $newFormat = $calls > $c['new_format_after'];

        $body = $newFormat
            ? ['profile' => ['username' => $username, 'likes' => $served['likes']], 'revision' => $served['revision']]
            : ['username' => $username, 'likes' => $served['likes'], 'revision' => $served['revision']];

        return UpstreamResponse::ok($body);
    }

    /** The truth for a profile: latest likes and revision. Used by profiles:report to check stored data. */
    public static function truth(string $username): ?array
    {
        $raw = Redis::get(self::PREFIX.'profile:'.$username);

        return $raw ? json_decode($raw, true)['current'] : null;
    }

    public static function reset(): void
    {
        $keys = Redis::keys(self::PREFIX.'*');
        $prefix = config('database.redis.options.prefix', '');

        foreach ($keys as $key) {
            Redis::del($prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
        }
    }

    /** Moves the profile forward sometimes. Atomic enough for a demo: one Lua script per call. */
    private function advance(string $username, float $bumpRate): array
    {
        $key = self::PREFIX.'profile:'.$username;
        $bump = $this->chance($bumpRate) ? 1 : 0;
        $extra = random_int(1, 900);

        $script = <<<'LUA'
            local raw = redis.call('GET', KEYS[1])
            local state
            if raw then state = cjson.decode(raw) else
                state = { current = { likes = 120000, revision = 10 }, previous = cjson.null }
            end
            if tonumber(ARGV[1]) == 1 then
                state.previous = { likes = state.current.likes, revision = state.current.revision }
                state.current = { likes = state.current.likes + tonumber(ARGV[2]), revision = state.current.revision + 1 }
            end
            local out = cjson.encode(state)
            redis.call('SET', KEYS[1], out)
            return out
        LUA;

        $state = json_decode((string) Redis::eval($script, 1, $key, $bump, $extra), true);

        return [$state['current'], $state['previous'] ?? null];
    }

    private function chance(float $rate): bool
    {
        return $rate > 0 && mt_rand() / mt_getrandmax() < $rate;
    }
}
