<?php

namespace App\Services\Profiles;

interface ProfileSource
{
    /** Never throws for upstream problems: a timeout comes back as status 0. */
    public function fetch(string $username, string $account = 'default'): UpstreamResponse;
}
