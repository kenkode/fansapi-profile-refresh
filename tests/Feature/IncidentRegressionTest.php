<?php

namespace Tests\Feature;

use App\Actions\LegacyRefreshProfileAction;
use App\Actions\RefreshesProfile;
use App\Actions\RefreshProfileAction;
use App\Support\IncidentScenarios;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The incident cases from the brief, run against the handler chosen by REFRESH_HANDLER.
 *
 *   php artisan test --group=incident                         -> fixed handler, all pass
 *   REFRESH_HANDLER=legacy php artisan test --group=incident  -> broken handler, 7 of 9 fail
 *
 * The second command is the "failing test before the fix".
 */
#[Group('incident')]
class IncidentRegressionTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return array_combine(
            array_keys(IncidentScenarios::cases()),
            array_map(fn ($c) => [$c], array_keys(IncidentScenarios::cases())),
        );
    }

    #[DataProvider('cases')]
    public function test_incident_case(string $case): void
    {
        $name = env('REFRESH_HANDLER', 'fixed') === 'legacy' ? 'legacy' : 'fixed';
        /** @var RefreshesProfile $handler */
        $handler = $name === 'legacy' ? app(LegacyRefreshProfileAction::class) : app(RefreshProfileAction::class);

        $result = IncidentScenarios::run($case, $handler, $name);
        $expect = IncidentScenarios::cases()[$case]['expect'];

        $this->assertSame($expect['likes'], $result['likes'], "[{$name}] {$case}: likes");
        $this->assertSame($expect['revision'], $result['revision'], "[{$name}] {$case}: revision");
        $this->assertSame($expect['synced'], $result['synced'], "[{$name}] {$case}: last_synced_at moved");
    }

    /** Records exactly what the broken handler does, so the bug stays documented after the fix. */
    public function test_legacy_handler_behaviour_is_recorded(): void
    {
        $legacy = app(LegacyRefreshProfileAction::class);

        $observed = [];
        foreach (array_keys(IncidentScenarios::cases()) as $case) {
            $r = IncidentScenarios::run($case, $legacy, 'legacy');
            $observed[$case] = [$r['likes'], $r['revision'], $r['synced']];
        }

        $this->assertSame([
            'old_format' => [120000, 10, true],
            'new_format' => [0, 11, true],          // likes moved to profile.likes, read as 0
            'http_429' => [0, 10, true],            // error counted as a successful refresh
            'http_500' => [0, 10, true],            // empty body counted as a successful refresh
            'missing_likes' => [0, 11, true],
            'out_of_order' => [120000, 10, true],   // late revision 10 overwrote revision 11
            'duplicate_delivery' => [0, 11, true],
            'explicit_zero' => [0, 11, true],       // correct, by luck
            'error_after_update' => [0, 11, true],  // good data wiped by a 500
        ], $observed);
    }

    public function test_fixed_handler_logs_the_real_outcome_of_each_attempt(): void
    {
        $fixed = app(RefreshProfileAction::class);

        $this->assertSame(['rate_limited'], IncidentScenarios::run('http_429', $fixed, 'fixed')['outcomes']);
        $this->assertSame(['upstream_error'], IncidentScenarios::run('http_500', $fixed, 'fixed')['outcomes']);
        $this->assertSame(['invalid_response'], IncidentScenarios::run('missing_likes', $fixed, 'fixed')['outcomes']);
        $this->assertSame(['updated', 'stale_ignored'], IncidentScenarios::run('out_of_order', $fixed, 'fixed')['outcomes']);
        $this->assertSame(['updated', 'verified_unchanged'], IncidentScenarios::run('duplicate_delivery', $fixed, 'fixed')['outcomes']);
    }
}
