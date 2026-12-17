<?php

namespace App\Actions;

use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use App\Services\Profiles\UpstreamResponse;

/**
 * THE BROKEN HANDLER, kept on purpose to reproduce the incident. Do not use in production.
 *
 * Three bugs, as in the brief:
 *   1. reads likes only from the top level of the JSON
 *   2. defaults a missing value to 0
 *   3. marks every response (429, 500, wrong format) as a successful refresh
 * And one more that the brief's revision field exposes:
 *   4. no revision check, so an older response arriving late overwrites newer data
 */
final class LegacyRefreshProfileAction implements RefreshesProfile
{
    public function execute(Profile $profile, UpstreamResponse $response, array $context = []): string
    {
        $body = is_array($response->body) ? $response->body : [];

        $likes = $body['likes'] ?? 0;
        $now = now();

        $profile->update([
            'likes' => $likes,
            'revision' => $body['revision'] ?? $profile->revision,
            'last_attempted_at' => $now,
            'last_synced_at' => $now,
            'last_outcome' => ProfileRefreshLog::LEGACY_SUCCESS,
        ]);

        ProfileRefreshLog::create([
            'profile_id' => $profile->id,
            'account' => $profile->account,
            'handler' => 'legacy',
            'outcome' => ProfileRefreshLog::LEGACY_SUCCESS,
            'http_status' => $response->status,
            'response_revision' => is_int($body['revision'] ?? null) ? $body['revision'] : null,
            'response_likes' => is_int($body['likes'] ?? null) ? $body['likes'] : null,
            'stored_likes' => $profile->likes,
            'stored_revision' => $profile->revision,
            'attempt' => $context['attempt'] ?? 1,
            'queue_wait_ms' => $context['queue_wait_ms'] ?? null,
            'duration_ms' => $context['duration_ms'] ?? null,
            'run_id' => $context['run_id'] ?? null,
        ]);

        return ProfileRefreshLog::LEGACY_SUCCESS;
    }
}
