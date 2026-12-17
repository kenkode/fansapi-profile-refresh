<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use App\Services\Profiles\ProfileSource;
use App\Services\Profiles\ScriptedProfileSource;
use App\Services\Profiles\UpstreamResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RefreshProfileJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No Redis needed in tests: the per-account limit is covered in the workload, not here.
        config([
            'fansapi.fairness.enabled' => false,
            'fansapi.refresh.max_attempts' => 3,
            'fansapi.refresh.retry_base_seconds' => 2,
            'fansapi.refresh.retry_cap_seconds' => 120,
        ]);
    }

    private function madison(): Profile
    {
        return Profile::factory()->madison()->create(['last_synced_at' => now()->subHours(2)]);
    }

    private function runWith(Profile $profile, UpstreamResponse ...$responses): RefreshProfileJob
    {
        $this->app->instance(ProfileSource::class, new ScriptedProfileSource(...$responses));

        $job = (new RefreshProfileJob($profile->id, $profile->account, 'test'))->withFakeQueueInteractions();
        $job->handle(app(ProfileSource::class), app(\App\Actions\RefreshProfileAction::class));

        return $job;
    }

    public function test_429_without_retry_after_is_released_with_a_random_delay_and_keeps_data(): void
    {
        $profile = $this->madison();
        $syncedBefore = $profile->last_synced_at;

        $job = $this->runWith($profile, new UpstreamResponse(429, null));

        $job->assertReleased();
        $profile->refresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertEquals($syncedBefore->timestamp, $profile->last_synced_at->timestamp);
        $this->assertSame('rate_limited', $profile->last_outcome);
    }

    public function test_retry_delay_is_randomized_and_bounded(): void
    {
        $job = new RefreshProfileJob(1);
        $delays = collect(range(1, 200))->map(fn () => $job->retryDelay(new UpstreamResponse(429, null), 3));

        // attempt 3: ceiling = min(120, 2 * 2^3) = 16
        $this->assertGreaterThanOrEqual(1, $delays->min());
        $this->assertLessThanOrEqual(16, $delays->max());
        $this->assertGreaterThan(5, $delays->unique()->count(), 'delays should vary, not all retry at once');
    }

    public function test_retry_after_header_is_respected_when_present(): void
    {
        $job = new RefreshProfileJob(1);
        $delay = $job->retryDelay(new UpstreamResponse(429, null, ['retry-after' => '30']), 1);

        $this->assertGreaterThanOrEqual(30, $delay);
        $this->assertLessThanOrEqual(33, $delay);
    }

    public function test_500_with_empty_body_is_released_and_keeps_data(): void
    {
        $profile = $this->madison();

        $job = $this->runWith($profile, new UpstreamResponse(500, null));

        $job->assertReleased();
        $this->assertSame(120000, $profile->fresh()->likes);
        $this->assertSame('upstream_error', $profile->fresh()->last_outcome);
    }

    public function test_gives_up_after_max_attempts_without_touching_data(): void
    {
        $profile = $this->madison();

        // Same job (same attempt counter), three upstream failures in a row.
        $source = new ScriptedProfileSource(new UpstreamResponse(500, null), new UpstreamResponse(500, null), new UpstreamResponse(500, null));
        $this->app->instance(ProfileSource::class, $source);
        $job = (new RefreshProfileJob($profile->id, $profile->account, 'test'))->withFakeQueueInteractions();

        for ($i = 0; $i < 3; $i++) {
            $job->handle($source, app(\App\Actions\RefreshProfileAction::class));
        }

        $profile->refresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame('gave_up', $profile->last_outcome);
        $this->assertSame(4, $profile->consecutive_failures);  // 3 failures + the gave_up record
        $this->assertSame(1, ProfileRefreshLog::where('outcome', 'gave_up')->count());
    }

    public function test_a_completed_job_is_not_proof_of_a_refresh(): void
    {
        $profile = $this->madison();

        // A 200 with no likes: the job finishes normally (not released, not failed)...
        $job = $this->runWith($profile, UpstreamResponse::ok(['revision' => 11]));
        $job->assertNotReleased();
        $job->assertNotFailed();

        // ...but the log and the profile say the refresh did not succeed.
        $this->assertSame('invalid_response', ProfileRefreshLog::latest('id')->value('outcome'));
        $this->assertSame('invalid_response', $profile->fresh()->last_outcome);
        $this->assertSame(120000, $profile->fresh()->likes);
    }

    public function test_new_format_success_updates_and_schedules_next_refresh(): void
    {
        $profile = $this->madison();

        $this->runWith($profile, UpstreamResponse::ok(['profile' => ['likes' => 121000], 'revision' => 11]));

        $profile->refresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertSame(0, $profile->consecutive_failures);
        $this->assertTrue($profile->next_refresh_at->isFuture());
    }

    public function test_same_profile_is_queued_only_once(): void
    {
        Queue::fake();
        $profile = $this->madison();

        RefreshProfileJob::dispatch($profile->id, $profile->account);
        RefreshProfileJob::dispatch($profile->id, $profile->account);

        Queue::assertPushed(RefreshProfileJob::class, 1);
    }
}
