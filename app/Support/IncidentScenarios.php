<?php

namespace App\Support;

use App\Actions\RefreshesProfile;
use App\Models\Profile;
use App\Services\Profiles\UpstreamResponse;
use Illuminate\Support\Carbon;

/**
 * The incident cases from the brief, in one place, so the console command and the tests run exactly the same thing.
 * Every case starts from the profile's last valid state: likes 120,000, revision 10.
 */
final class IncidentScenarios
{
    public const START_LIKES = 120000;

    public const START_REVISION = 10;

    public static function oldFormat(): UpstreamResponse
    {
        return UpstreamResponse::ok(['likes' => 120000, 'revision' => 10]);
    }

    public static function newFormat(): UpstreamResponse
    {
        return UpstreamResponse::ok(['profile' => ['likes' => 121000], 'revision' => 11]);
    }

    /**
     * @return array<string, array{description:string, responses: list<UpstreamResponse>, expect: array{likes:?int, revision:?int, synced:bool}}>
     */
    public static function cases(): array
    {
        return [
            'old_format' => [
                'description' => 'Old format {likes:120000, revision:10}',
                'responses' => [self::oldFormat()],
                'expect' => ['likes' => 120000, 'revision' => 10, 'synced' => true],
            ],
            'new_format' => [
                'description' => 'New format {profile:{likes:121000}, revision:11}',
                'responses' => [self::newFormat()],
                'expect' => ['likes' => 121000, 'revision' => 11, 'synced' => true],
            ],
            'http_429' => [
                'description' => 'HTTP 429, no Retry-After, no body',
                'responses' => [new UpstreamResponse(429, null)],
                'expect' => ['likes' => 120000, 'revision' => 10, 'synced' => false],
            ],
            'http_500' => [
                'description' => 'HTTP 500, empty body',
                'responses' => [new UpstreamResponse(500, null)],
                'expect' => ['likes' => 120000, 'revision' => 10, 'synced' => false],
            ],
            'missing_likes' => [
                'description' => 'HTTP 200 with no likes anywhere {revision:11}',
                'responses' => [UpstreamResponse::ok(['revision' => 11])],
                'expect' => ['likes' => 120000, 'revision' => 10, 'synced' => false],
            ],
            'out_of_order' => [
                'description' => 'Revision 11 (new format), then late revision 10 (old format)',
                'responses' => [self::newFormat(), self::oldFormat()],
                'expect' => ['likes' => 121000, 'revision' => 11, 'synced' => true],
            ],
            'duplicate_delivery' => [
                'description' => 'Same revision 11 response delivered twice (worker crash / redelivery)',
                'responses' => [self::newFormat(), self::newFormat()],
                'expect' => ['likes' => 121000, 'revision' => 11, 'synced' => true],
            ],
            'explicit_zero' => [
                'description' => 'Real zero {likes:0, revision:11} is valid data',
                'responses' => [UpstreamResponse::ok(['likes' => 0, 'revision' => 11])],
                'expect' => ['likes' => 0, 'revision' => 11, 'synced' => true],
            ],
            'error_after_update' => [
                'description' => 'Revision 11, then HTTP 500: keeps 121000 and the sync time of revision 11',
                'responses' => [self::newFormat(), new UpstreamResponse(500, null)],
                'expect' => ['likes' => 121000, 'revision' => 11, 'synced' => true],
            ],
        ];
    }

    /**
     * Runs one case against a handler on a fresh profile.
     *
     * @return array{likes:?int, revision:?int, synced:bool, outcomes: list<string>, pass:bool}
     */
    public static function run(string $case, RefreshesProfile $handler, string $handlerName, ?string $runId = null): array
    {
        $definition = self::cases()[$case];
        $before = Carbon::now()->subHours(2)->startOfSecond();

        Profile::query()->where('username', "incident-{$case}-{$handlerName}")->delete();

        $profile = Profile::create([
            'username' => "incident-{$case}-{$handlerName}",
            'account' => 'incident',
            'likes' => self::START_LIKES,
            'revision' => self::START_REVISION,
            'last_synced_at' => $before,
            'last_attempted_at' => $before,
        ]);

        $outcomes = [];
        foreach ($definition['responses'] as $i => $response) {
            $outcomes[] = $handler->execute($profile->fresh(), $response, [
                'handler' => $handlerName,
                'run_id' => $runId,
                'attempt' => $i + 1,
            ]);
        }

        $profile->refresh();

        $result = [
            'likes' => $profile->likes,
            'revision' => $profile->revision,
            'synced' => $profile->last_synced_at !== null && $profile->last_synced_at->gt($before),
            'outcomes' => $outcomes,
        ];

        $expect = $definition['expect'];
        $result['pass'] = $result['likes'] === $expect['likes']
            && $result['revision'] === $expect['revision']
            && $result['synced'] === $expect['synced'];

        return $result;
    }
}
