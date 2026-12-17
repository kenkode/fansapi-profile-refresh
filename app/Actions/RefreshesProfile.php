<?php

namespace App\Actions;

use App\Models\Profile;
use App\Services\Profiles\UpstreamResponse;

interface RefreshesProfile
{
    /**
     * Applies one upstream response to a profile and records what happened.
     *
     * @param  array{handler?:string, run_id?:?string, attempt?:int, queue_wait_ms?:?int, duration_ms?:?int}  $context
     * @return string a ProfileRefreshLog outcome
     */
    public function execute(Profile $profile, UpstreamResponse $response, array $context = []): string;
}
