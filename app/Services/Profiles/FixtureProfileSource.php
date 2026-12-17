<?php

namespace App\Services\Profiles;

/** Reads tests/Fixtures/{username}.json. Lets the app run with no network and no API key. */
final class FixtureProfileSource implements ProfileSource
{
    public function fetch(string $username, string $account = 'default'): UpstreamResponse
    {
        $path = base_path("tests/Fixtures/{$username}.json");

        if (! is_file($path)) {
            return new UpstreamResponse(404, ['error' => 'not found']);
        }

        return UpstreamResponse::ok(json_decode((string) file_get_contents($path), true));
    }
}
